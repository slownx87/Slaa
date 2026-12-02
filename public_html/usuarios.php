<?php
require_once __DIR__ . '/_vn_security.php'; // sessão/cookie/permissões antes do session_start()
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/config.php";
if (is_file(__DIR__ . "/auth.php")) { require_once __DIR__ . "/auth.php"; }

if (function_exists('mysqli_report')) { mysqli_report(MYSQLI_REPORT_OFF); }

$conexao = $conn ?? $con ?? $link ?? $mysqli ?? $conexao ?? null;
$pagina_atual = basename($_SERVER['PHP_SELF']);

if (!$conexao || !($conexao instanceof mysqli)) {
    die("Erro: conexão com o banco não encontrada.");
}

if (!isset($_SESSION['cargo']) || strtolower(trim((string)$_SESSION['cargo'])) !== 'admin') {
    header("Location: login.php");
    exit;
}

$success = "";
$error   = "";

$colId        = "";
$colLogin     = "";
$colSenha     = "";
$colCargo     = "";
$temClienteId = false;
$temIdTec     = false;
$tipoClienteId = "";

/* ============================= */
/* HELPERS */
/* ============================= */

function esc($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function valorIntOuNull($valor)
{
    if ($valor === null || $valor === '') {
        return null;
    }

    $texto = preg_replace('/\D+/', '', (string)$valor);

    if ($texto === '') {
        return null;
    }

    return (int)$texto;
}

function valorStrOuNull($valor)
{
    $valor = trim((string)$valor);
    return $valor === '' ? null : $valor;
}

function normalizarListaIdsCliente($valor)
{
    if (is_array($valor)) {
        $valor = implode(',', $valor);
    }

    $texto = trim((string)$valor);

    if ($texto === '') {
        return null;
    }

    $partes = preg_split('/[^0-9]+/', $texto);
    $ids = [];

    foreach ($partes as $parte) {
        $parte = trim((string)$parte);

        if ($parte === '' || !ctype_digit($parte)) {
            continue;
        }

        $id = (int)$parte;

        if ($id > 0) {
            $ids[] = $id;
        }
    }

    $ids = array_values(array_unique($ids));

    if (empty($ids)) {
        return null;
    }

    sort($ids);

    return implode(',', $ids);
}

function colunaExiste(mysqli $conexao, string $tabela, string $coluna): bool
{
    $tabela = mysqli_real_escape_string($conexao, $tabela);
    $coluna = mysqli_real_escape_string($conexao, $coluna);

    $res = mysqli_query($conexao, "SHOW COLUMNS FROM `$tabela` LIKE '$coluna'");

    return $res && mysqli_num_rows($res) > 0;
}

function tipoColuna(mysqli $conexao, string $tabela, string $coluna): string
{
    $tabela = mysqli_real_escape_string($conexao, $tabela);
    $coluna = mysqli_real_escape_string($conexao, $coluna);

    $res = mysqli_query($conexao, "SHOW COLUMNS FROM `$tabela` LIKE '$coluna'");

    if (!$res || mysqli_num_rows($res) === 0) {
        return '';
    }

    $row = mysqli_fetch_assoc($res);

    return strtolower((string)($row['Type'] ?? ''));
}

function clienteIdAceitaLista(string $tipo): bool
{
    if ($tipo === '') {
        return true;
    }

    return (
        str_contains($tipo, 'char') ||
        str_contains($tipo, 'text') ||
        str_contains($tipo, 'json') ||
        str_contains($tipo, 'set')
    );
}

function valorClienteParaSalvar($valorNormalizado, string $tipoClienteId)
{
    if ($valorNormalizado === null) {
        return null;
    }

    if (clienteIdAceitaLista($tipoClienteId)) {
        return $valorNormalizado;
    }

    $partes = explode(',', $valorNormalizado);

    return isset($partes[0]) ? (int)$partes[0] : null;
}

function descobrirColunasAdmins(mysqli $conexao): array
{
    $dados = [
        'colId' => '',
        'colLogin' => '',
        'colSenha' => '',
        'colCargo' => '',
        'temClienteId' => false,
        'temIdTec' => false,
        'tipoClienteId' => '',
    ];

    $resCol = mysqli_query($conexao, "SHOW COLUMNS FROM admins");

    if ($resCol) {
        while ($col = mysqli_fetch_assoc($resCol)) {
            $fieldOriginal = $col['Field'];
            $f = strtolower($fieldOriginal);
            $key = strtoupper((string)($col['Key'] ?? ''));

            if ($dados['colId'] === '' && ($key === 'PRI' || in_array($f, ['id', 'id_admin', 'admin_id'], true))) {
                $dados['colId'] = $fieldOriginal;
            }

            if ($dados['colLogin'] === '' && in_array($f, ['admin', 'usuario', 'login', 'user', 'username', 'nome'], true)) {
                $dados['colLogin'] = $fieldOriginal;
            }

            if ($dados['colSenha'] === '' && in_array($f, ['senha', 'pass', 'password'], true)) {
                $dados['colSenha'] = $fieldOriginal;
            }

            if ($dados['colCargo'] === '' && in_array($f, ['cargo', 'tipo', 'perfil', 'role'], true)) {
                $dados['colCargo'] = $fieldOriginal;
            }

            if ($f === 'cliente_id') {
                $dados['temClienteId'] = true;
                $dados['tipoClienteId'] = strtolower((string)($col['Type'] ?? ''));
            }

            if ($f === 'id_tec') {
                $dados['temIdTec'] = true;
            }
        }
    }

    if ($dados['colId'] === '') {
        $dados['colId'] = 'id';
    }

    return $dados;
}

function listarTecnicosLocais(mysqli $conexao, string $colId, string $colLogin, string $colCargo, bool $temIdTec): array
{
    $tecnicos = [];

    $select = "`$colId` AS id_base, `$colLogin` AS login_base";

    if ($temIdTec) {
        $select .= ", id_tec";
    } else {
        $select .= ", NULL AS id_tec";
    }

    if ($colCargo !== '') {
        $select .= ", `$colCargo` AS cargo_base";
    } else {
        $select .= ", NULL AS cargo_base";
    }

    $where = "";

    if ($colCargo !== '') {
        $where = "WHERE LOWER(COALESCE(`$colCargo`, '')) IN ('funcionario', 'admin', 'colaborador', 'tecnico', 'técnico')";
    }

    $sql = "
        SELECT {$select}
        FROM admins
        {$where}
        ORDER BY `$colLogin` ASC
    ";

    $res = mysqli_query($conexao, $sql);

    if (!$res) {
        return [];
    }

    while ($row = mysqli_fetch_assoc($res)) {
        $idBase = (int)($row['id_base'] ?? 0);
        $idTec = (int)($row['id_tec'] ?? 0);
        $valor = $idTec > 0 ? $idTec : $idBase;
        $nome = trim((string)($row['login_base'] ?? ''));

        if ($valor <= 0 || $nome === '') {
            continue;
        }

        $tecnicos[$valor] = [
            'id' => $valor,
            'nome' => $nome,
            'cargo' => trim((string)($row['cargo_base'] ?? '')),
        ];
    }

    uasort($tecnicos, static function ($a, $b) {
        return strcasecmp((string)$a['nome'], (string)$b['nome']);
    });

    return array_values($tecnicos);
}

function renderCampoTecnicoLocal($name, $id, $valorAtual, $listaTecnicos, $habilitado = true)
{
    $valorAtual = (string)$valorAtual;
    $disabled = $habilitado ? '' : ' disabled';
    $listId = $id . '_lista';

    echo '<input type="number" name="' . esc($name) . '" id="' . esc($id) . '" list="' . esc($listId) . '" placeholder="Opcional" value="' . esc($valorAtual) . '"' . $disabled . '>';

    if (!empty($listaTecnicos)) {
        echo '<datalist id="' . esc($listId) . '">';

        foreach ($listaTecnicos as $tec) {
            $tecId = (int)($tec['id'] ?? 0);

            if ($tecId <= 0) {
                continue;
            }

            $nome = $tec['nome'] ?? ('Técnico ' . $tecId);
            echo '<option value="' . $tecId . '">ID ' . $tecId . ' - ' . esc($nome) . '</option>';
        }

        echo '</datalist>';
    }
}

/* ============================= */
/* CLIENTES PARA ESCOLHER PELO NOME */
/* ============================= */

/* Clientes (id, nome, telefone) para o seletor: quem cadastra o usuário escolhe o cliente pelo nome, não pelo número. */
function listarClientesParaSeletor(mysqli $conexao): array
{
    $res = @mysqli_query($conexao, "SHOW TABLES LIKE 'clientes'");

    if (!$res || mysqli_num_rows($res) === 0) {
        return [];
    }

    $idCol = '';

    foreach (['id', 'cliente_id', 'id_cliente'] as $c) {
        if (colunaExiste($conexao, 'clientes', $c)) {
            $idCol = $c;
            break;
        }
    }

    if ($idCol === '') {
        return [];
    }

    $nomes = [];

    foreach (['nome', 'nome_cliente', 'razao_cliente', 'razao_social', 'fantasia', 'fantasia_cliente', 'cliente'] as $c) {
        if (colunaExiste($conexao, 'clientes', $c)) {
            $nomes[] = "NULLIF(TRIM(`$c`), '')";
        }
    }

    $nomeExpr = $nomes
        ? 'COALESCE(' . implode(', ', $nomes) . ", CONCAT('Cliente #', `$idCol`))"
        : "CONCAT('Cliente #', `$idCol`)";

    $telExpr = "''";

    foreach (['telefone', 'telefone_cliente', 'celular', 'celular_cliente', 'fone', 'contato'] as $c) {
        if (colunaExiste($conexao, 'clientes', $c)) {
            $telExpr = "COALESCE(NULLIF(TRIM(`$c`), ''), '')";
            break;
        }
    }

    $sql = "SELECT `$idCol` AS id, $nomeExpr AS nome, $telExpr AS tel FROM clientes ORDER BY nome ASC, `$idCol` ASC LIMIT 3000";
    $res = mysqli_query($conexao, $sql);

    if (!$res) {
        return [];
    }

    $lista = [];

    while ($row = mysqli_fetch_assoc($res)) {
        $id = (int)($row['id'] ?? 0);

        if ($id <= 0) {
            continue;
        }

        $lista[] = ['id' => $id, 'nome' => trim((string)($row['nome'] ?? '')), 'tel' => trim((string)($row['tel'] ?? ''))];
    }

    return $lista;
}

/* "2,4" -> "Condomínio A, Padaria B" (id sem cadastro aparece como #id) */
function nomesDosClientes($lista, array $mapa): string
{
    $partes = preg_split('/[^0-9]+/', (string)$lista);
    $nomes = [];

    foreach ($partes as $p) {
        if ($p === '' || !ctype_digit($p)) {
            continue;
        }

        $id = (int)$p;
        $nomes[] = $mapa[$id] ?? ('#' . $id . ' (cliente não encontrado)');
    }

    return implode(', ', $nomes);
}

/*
   Campo "Clientes": mostra os escolhidos (com X para tirar) e o botão que abre a lista com pesquisa.
   O valor continua indo no mesmo campo de sempre (name), com os números separados por vírgula: o resto da página não muda.
   Sem nenhum cliente cadastrado, cai no campo de números de antes.
*/
function renderSeletorClientes($name, $id, $valorAtual, array $clientes)
{
    if (empty($clientes)) {
        echo '<input type="text" name="' . esc($name) . '" id="' . esc($id) . '" value="' . esc($valorAtual) . '" placeholder="Opcional. Ex: 2,4,6,12">';
        return;
    }

    echo '<div class="cli-sel" data-cli-sel>';
    echo '<input type="hidden" name="' . esc($name) . '" id="' . esc($id) . '" value="' . esc($valorAtual) . '" data-cli-valor>';
    echo '<div class="cli-chips" data-cli-chips></div>';
    echo '<button type="button" class="cli-abrir" data-cli-abrir><i class="fas fa-user-plus"></i> <span data-cli-rotulo>Selecionar cliente</span></button>';
    echo '</div>';
}

/* ============================= */
/* DESCOBRIR ESTRUTURA */
/* ============================= */

$cols = descobrirColunasAdmins($conexao);
$colId = $cols['colId'];
$colLogin = $cols['colLogin'];
$colSenha = $cols['colSenha'];
$colCargo = $cols['colCargo'];
$temClienteId = $cols['temClienteId'];
$temIdTec = $cols['temIdTec'];
$tipoClienteId = $cols['tipoClienteId'];

if ($colLogin === '' || $colSenha === '') {
    $error = "Não foi possível localizar as colunas de login e senha na tabela admins.";
}

/* Modelos de PDF já cadastrados (pdf_templates/*.json, os mesmos de "OS Concluídas"): [id => nome]. */
function listarModelosPdf()
{
    $out = [];

    foreach ((array)glob(__DIR__ . '/pdf_templates/*.json') as $f) {
        $id = basename((string)$f, '.json');

        if (!preg_match('/^[a-z0-9_-]{1,48}$/i', $id)) {
            continue;
        }

        $j = json_decode((string)@file_get_contents($f), true);
        $out[$id] = (is_array($j) && trim((string)($j['nome'] ?? '')) !== '') ? trim((string)$j['nome']) : $id;
    }

    asort($out, SORT_NATURAL | SORT_FLAG_CASE);

    return $out;
}

/* PDF da OS que o cliente baixa na área dele: '' = automática (marca da categoria da OS) ou um dos modelos de PDF cadastrados.
   Sem nenhum modelo cadastrado, oferece as duas marcas do sistema. Coluna criada na primeira vez. */
$marcasPdf = ['' => 'Automática (pela categoria da OS)'];
$modelosPdf = listarModelosPdf();

if ($modelosPdf) {
    foreach ($modelosPdf as $idModelo => $nomeModelo) {
        $marcasPdf[$idModelo] = $nomeModelo;
    }
} else {
    $marcasPdf['cftv'] = 'VN System';
    $marcasPdf['serralheria'] = 'Expresso Serralheria';
}

$temPdfMarca = colunaExiste($conexao, 'admins', 'pdf_marca');

if (!$temPdfMarca) {
    @mysqli_query($conexao, "ALTER TABLE admins ADD COLUMN pdf_marca VARCHAR(48) NULL");
    $temPdfMarca = colunaExiste($conexao, 'admins', 'pdf_marca');
}

function pdfMarcaValida($v, array $marcas)
{
    $v = trim((string)$v);

    foreach ($marcas as $k => $rotulo) {
        if ($v !== '' && (string)$k !== '' && strcasecmp((string)$k, $v) === 0) {
            return (string)$k;
        }
    }

    return null;
}

if ($temClienteId && !clienteIdAceitaLista($tipoClienteId)) {
    $error = $error ?: "A coluna cliente_id ainda não aceita vários IDs. Altere para TEXT ou VARCHAR antes de usar valores como 2,4,6,12.";
}

/* ============================= */
/* CRIAR USUÁRIO */
/* ============================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['btn_criar']) && $error === '') {
    $valLogin = valorStrOuNull($_POST['login'] ?? '');
    $senhaRaw = (string)($_POST['senha'] ?? '');
    $valClienteIdNormalizado = normalizarListaIdsCliente($_POST['cliente_id'] ?? null);
    $valClienteId = valorClienteParaSalvar($valClienteIdNormalizado, $tipoClienteId);
    $valIdTec = valorIntOuNull($_POST['id_tec'] ?? null);
    $valCargo = valorStrOuNull($_POST['cargo'] ?? '');
    $valPdfMarca = pdfMarcaValida($_POST['pdf_marca'] ?? '', $marcasPdf);

    if ($valLogin === null || $senhaRaw === '') {
        $error = "Preencha login e senha.";
    } else {
        $loginEsc = mysqli_real_escape_string($conexao, $valLogin);
        $sqlCheck = "SELECT `$colId` FROM admins WHERE `$colLogin` = '$loginEsc' LIMIT 1";
        $check = mysqli_query($conexao, $sqlCheck);

        if ($check === false) {
            $error = "Erro ao validar usuário existente: " . mysqli_error($conexao);
        } elseif (mysqli_num_rows($check) > 0) {
            $error = "O usuário '{$valLogin}' já existe!";
        } else {
            $colunas = ["`$colLogin`", "`$colSenha`"];
            $valores = [
                "'" . $loginEsc . "'",
                "'" . mysqli_real_escape_string($conexao, password_hash($senhaRaw, PASSWORD_DEFAULT)) . "'"
            ];

            if ($temClienteId) {
                $colunas[] = '`cliente_id`';
                $valores[] = ($valClienteId === null ? 'NULL' : "'" . mysqli_real_escape_string($conexao, (string)$valClienteId) . "'");
            }

            if ($temIdTec) {
                $colunas[] = '`id_tec`';
                $valores[] = ($valIdTec === null ? 'NULL' : (string)$valIdTec);
            }

            if ($temPdfMarca) {
                $colunas[] = '`pdf_marca`';
                $valores[] = ($valPdfMarca === null ? 'NULL' : "'" . mysqli_real_escape_string($conexao, $valPdfMarca) . "'");
            }

            if ($colCargo !== '') {
                $cargoFinal = $valCargo ?? 'funcionario';
                $colunas[] = "`$colCargo`";
                $valores[] = "'" . mysqli_real_escape_string($conexao, $cargoFinal) . "'";
            }

            $sqlInsert = "INSERT INTO admins (" . implode(', ', $colunas) . ") VALUES (" . implode(', ', $valores) . ")";

            if (mysqli_query($conexao, $sqlInsert)) {
                $success = "Acesso criado com sucesso!";
            } else {
                error_log('VN System [usuarios] criar: ' . mysqli_error($conexao));
                $error = "Não foi possível criar o usuário. Confira os dados e tente novamente.";
            }
        }
    }
}

/* ============================= */
/* EDITAR USUÁRIO */
/* ============================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['btn_editar']) && $error === '') {
    $idEdit = (int)($_POST['id_edit'] ?? 0);
    $loginEdit = valorStrOuNull($_POST['login_edit'] ?? '');
    $senhaEdit = (string)($_POST['senha_edit'] ?? '');
    $cliIdEditNormalizado = normalizarListaIdsCliente($_POST['cliente_id_edit'] ?? null);
    $cliIdEdit = valorClienteParaSalvar($cliIdEditNormalizado, $tipoClienteId);
    $idTecEdit = valorIntOuNull($_POST['id_tec_edit'] ?? null);
    $cargoEdit = valorStrOuNull($_POST['cargo_edit'] ?? '');
    $pdfMarcaEdit = pdfMarcaValida($_POST['pdf_marca_edit'] ?? '', $marcasPdf);

    if ($idEdit <= 0 || $loginEdit === null) {
        $error = "Dados inválidos para edição.";
    } else {
        $loginEditEsc = mysqli_real_escape_string($conexao, $loginEdit);
        $sqlCheckEdit = "SELECT `$colId` FROM admins WHERE `$colLogin` = '$loginEditEsc' AND `$colId` <> $idEdit LIMIT 1";
        $checkEdit = mysqli_query($conexao, $sqlCheckEdit);

        if ($checkEdit === false) {
            $error = "Erro ao validar edição: " . mysqli_error($conexao);
        } elseif (mysqli_num_rows($checkEdit) > 0) {
            $error = "Já existe outro usuário com esse login.";
        } else {
            $sets = ["`$colLogin` = '$loginEditEsc'"];

            if ($temClienteId) {
                $sets[] = "`cliente_id` = " . ($cliIdEdit === null ? 'NULL' : "'" . mysqli_real_escape_string($conexao, (string)$cliIdEdit) . "'");
            }

            if ($temIdTec) {
                $sets[] = "`id_tec` = " . ($idTecEdit === null ? 'NULL' : (string)$idTecEdit);
            }

            if ($temPdfMarca) {
                $sets[] = "`pdf_marca` = " . ($pdfMarcaEdit === null ? 'NULL' : "'" . mysqli_real_escape_string($conexao, $pdfMarcaEdit) . "'");
            }

            if ($colCargo !== '' && $cargoEdit !== null) {
                $sets[] = "`$colCargo` = '" . mysqli_real_escape_string($conexao, $cargoEdit) . "'";
            }

            if ($senhaEdit !== '') {
                $sets[] = "`$colSenha` = '" . mysqli_real_escape_string($conexao, password_hash($senhaEdit, PASSWORD_DEFAULT)) . "'";
            }

            $sqlUpd = "UPDATE admins SET " . implode(', ', $sets) . " WHERE `$colId` = $idEdit LIMIT 1";

            if (mysqli_query($conexao, $sqlUpd)) {
                $success = "Usuário atualizado com sucesso!";
            } else {
                error_log('VN System [usuarios] atualizar: ' . mysqli_error($conexao));
                $error = "Não foi possível atualizar o usuário. Confira os dados e tente novamente.";
            }
        }
    }
}

/* ============================= */
/* EXCLUIR USUÁRIO */
/* ============================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['btn_excluir']) && $error === '') {
    $idExcluir = (int)($_POST['id_excluir'] ?? 0);

    if ($idExcluir <= 0) {
        $error = "ID inválido para exclusão.";
    } else {
        $sqlDelete = "DELETE FROM admins WHERE `$colId` = $idExcluir LIMIT 1";

        if (mysqli_query($conexao, $sqlDelete)) {
            $success = "Usuário excluído com sucesso!";
        } else {
            $error = "Erro ao excluir usuário: " . mysqli_error($conexao);
        }
    }
}

/* ============================= */
/* LISTAS */
/* ============================= */

$listaTecnicos = listarTecnicosLocais($conexao, $colId, $colLogin, $colCargo, $temIdTec);

$clientesSeletor = listarClientesParaSeletor($conexao);
$nomesClientes = [];

foreach ($clientesSeletor as $cliSel) {
    $nomesClientes[(int)$cliSel['id']] = $cliSel['nome'];
}

$admins = [];
$res = mysqli_query($conexao, "SELECT * FROM admins ORDER BY `$colId` DESC");

if ($res) {
    while ($row = mysqli_fetch_assoc($res)) {
        $admins[] = $row;
    }
} else {
    $error = $error ?: ("Erro ao listar usuários: " . mysqli_error($conexao));
}
?>
<?php
require_once __DIR__ . '/_vn_ui.php';
ob_start();
?>
<style>
        :root {
            --bg: #050810;
            --card: #0f172a;
            --card2: #111c31;
            --line: rgba(59, 130, 246, .25);
            --line2: rgba(255,255,255,.08);
            --text: #ffffff;
            --muted: #94a3b8;
            --blue: #3b82f6;
            --blue2: #2563eb;
            --green: #4ade80;
            --yellow: #facc15;
            --red: #f87171;
            --sidebar: #07111f;
            --sidebar-text: #cbd5e1;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        /*
           overflow-x:hidden no body (com o html sem overflow) faz o body virar
           um segundo container de rolagem: o overflow-y computa para auto e o
           celular fica com dois scrollers disputando o toque — dava para descer
           mas não para voltar. No html clipa a horizontal com um scroller só.
        */
        html { overflow-x: hidden; }

        body {
            font-family: "Inter", Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
        }

        a {
            text-decoration: none;
        }

        .topbar {
            height: 68px;
            background: rgba(10, 19, 34, .98);
            border-bottom: 1px solid var(--line);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 22px;
            position: sticky;
            top: 0;
            z-index: 20;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            font-weight: 800;
            color: var(--text);
        }

        .brand img {
            height: 40px;
            max-width: 140px;
            object-fit: contain;
        }

        .brand span {
            color: var(--primary-fg);
            letter-spacing: .2px;
        }

        .menu-btn {
            display: none;
            border: 1px solid var(--line);
            background: rgba(59,130,246,.14);
            color: var(--text);
            border-radius: 10px;
            padding: 10px 13px;
            font-weight: 800;
            cursor: pointer;
        }

        .layout {
            display: flex;
            min-height: calc(100vh - 68px);
        }

        .sidebar {
            width: 265px;
            background: linear-gradient(180deg, #07111f 0%, #050810 100%);
            color: var(--sidebar-text);
            padding: 16px 14px;
            flex-shrink: 0;
            border-right: 1px solid var(--line);
        }

        .sidebar-title {
            color: var(--muted);
            font-size: .72rem;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: .08em;
            margin: 4px 8px 12px;
        }

        .side-btn {
            min-height: 48px;
            display: flex;
            align-items: center;
            gap: 11px;
            color: var(--sidebar-text);
            padding: 12px 13px;
            border-radius: 12px;
            margin-bottom: 8px;
            font-size: .95rem;
            font-weight: 700;
            border: 1px solid rgba(255,255,255,.06);
            background: rgba(255,255,255,.025);
            transition: .18s ease;
        }

        .side-btn i {
            width: 22px;
            text-align: center;
            color: var(--primary-fg);
            font-size: 1rem;
            flex-shrink: 0;
        }

        .side-btn:hover {
            background: rgba(59,130,246,.14);
            border-color: rgba(59,130,246,.45);
            color: #fff;
            transform: translateX(2px);
        }

        .side-btn.active {
            background: var(--blue);
            border-color: var(--blue);
            color: #020617;
            box-shadow: 0 8px 22px rgba(59,130,246,.22);
        }

        .side-btn.active i {
            color: #020617;
        }

        .side-btn.logout {
            margin-top: 18px;
            color: #fecaca !important;
            border-top: 1px solid rgba(255,255,255,.10);
            padding-top: 14px !important;
            background: rgba(248,113,113,.07);
            border-color: rgba(248,113,113,.20);
        }

        .side-btn.logout i {
            color: var(--red);
        }

        .content {
            flex: 1;
            padding: 24px;
            max-width: 1500px;
            margin: 0 auto;
            width: 100%;
        }

        .page-header,
        .card {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 16px;
            margin-bottom: 18px;
        }

        .page-header {
            padding: 20px;
        }

        .page-header h1 {
            color: var(--primary-fg);
            font-size: 1.55rem;
            margin-bottom: 8px;
        }

        .page-header p {
            color: var(--muted);
            line-height: 1.5;
            font-size: .95rem;
        }

        .card {
            padding: 24px;
        }

        .card-title {
            color: var(--primary-fg);
            font-size: 1.1rem;
            margin-bottom: 18px;
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 800;
        }

        .grid-form {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr)) auto;
            gap: 14px;
            align-items: end;
        }

        .field-group {
            min-width: 0;
        }

        label {
            display: block;
            margin-bottom: 8px;
            color: var(--muted);
            font-size: .82rem;
            font-weight: 900;
            text-transform: uppercase;
        }

        input,
        select {
            width: 100%;
            padding: 14px;
            background: #050810;
            border: 1px solid var(--line);
            border-radius: 12px;
            color: white;
            outline: none;
            font-family: inherit;
            font-size: .95rem;
        }

        input:focus,
        select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(59,130,246,.14);
        }

        .hint {
            display: block;
            margin-top: 8px;
            color: var(--muted);
            font-size: .78rem;
            line-height: 1.45;
        }

        .btn {
            min-height: 46px;
            border: 1px solid transparent;
            border-radius: 12px;
            font-weight: 900;
            cursor: pointer;
            transition: .18s ease;
            padding: 12px 16px;
            font-family: inherit;
        }

        .btn-primary {
            background: var(--blue);
            color: #020617;
        }

        .btn-primary:hover {
            background: #60a5fa;
        }

        .btn-secondary {
            background: rgba(59,130,246,.12);
            border-color: rgba(59,130,246,.35);
            color: #fff;
        }

        .btn-secondary:hover {
            background: rgba(59,130,246,.24);
        }

        .btn-danger {
            background: rgba(248,113,113,.13);
            border-color: rgba(248,113,113,.42);
            color: #fff;
        }

        .btn-danger:hover {
            background: rgba(248,113,113,.25);
        }

        .btn-icon {
            width: 42px;
            min-width: 42px;
            padding: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .actions-inline {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }

        .alert {
            padding: 14px 16px;
            border-radius: 12px;
            margin-bottom: 16px;
            border: 1px solid var(--line);
            font-weight: 700;
        }

        .alert-success {
            color: var(--green);
            border-color: rgba(74,222,128,.35);
            background: rgba(74,222,128,.10);
        }

        .alert-error {
            color: var(--red);
            border-color: rgba(248,113,113,.35);
            background: rgba(248,113,113,.10);
        }

        .table-container {
            overflow-x: auto;
            border-radius: 16px;
            border: 1px solid var(--line2);
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 980px;
            background: rgba(0,0,0,.12);
        }

        th {
            text-align: left;
            color: var(--muted);
            padding: 14px;
            border-bottom: 1px solid var(--line);
            font-size: .82rem;
            font-weight: 900;
            text-transform: uppercase;
            white-space: nowrap;
            background: rgba(59,130,246,.06);
        }

        td {
            padding: 14px;
            border-bottom: 1px solid rgba(255,255,255,.06);
            vertical-align: middle;
        }

        tr:last-child td {
            border-bottom: none;
        }

        .login-name {
            font-weight: 800;
            color: #fff;
        }

        .ids-cell {
            white-space: normal;
            word-break: break-word;
            max-width: 220px;
        }

        .badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 10px;
            border-radius: 999px;
            font-size: .78rem;
            font-weight: 900;
            border: 1px solid;
            white-space: nowrap;
        }

        .badge-admin {
            color: var(--primary-ink);
            border-color: var(--primary-soft);
            background: var(--primary-softer);
        }

        .badge-cliente {
            color: var(--warn-text);
            border-color: var(--warn-line);
            background: var(--warn-bg);
        }

        .table-help {
            margin-top: 10px;
            color: var(--muted);
            font-size: .85rem;
            line-height: 1.5;
        }

        .mobile-list {
            display: none;
            gap: 12px;
            flex-direction: column;
        }

        .user-card {
            border: 1px solid var(--line2);
            border-radius: 16px;
            background: var(--surface-2);
            padding: 14px;
        }

        .user-card-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 12px;
        }

        .user-card h3 {
            color: var(--primary-fg);
            font-size: 1rem;
            margin-bottom: 4px;
            word-break: break-word;
        }

        .user-meta {
            color: var(--muted);
            font-size: .9rem;
            display: grid;
            gap: 6px;
        }

        .user-actions {
            display: flex;
            gap: 8px;
            margin-top: 14px;
            flex-wrap: wrap;
        }

        .modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.85);
            justify-content: center;
            align-items: center;
            z-index: 2000;
            backdrop-filter: blur(6px);
            padding: 16px;
        }

        .modal-content {
            background: var(--card);
            padding: 22px;
            border-radius: 20px;
            width: 100%;
            max-width: 480px;
            border: 1px solid var(--line);
            box-shadow: 0 10px 35px rgba(0,0,0,.35);
            max-height: 92vh;
            overflow-y: auto;
        }

        .modal-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            margin-bottom: 18px;
        }

        .modal-top h3 {
            color: var(--primary-fg);
            font-size: 1.05rem;
        }

        .close-modal {
            cursor: pointer;
            color: var(--red);
            font-size: 24px;
            line-height: 1;
        }

        .modal-actions {
            display: flex;
            gap: 10px;
            margin-top: 22px;
        }

        .modal-actions .btn {
            flex: 1;
        }

        @media (max-width: 1100px) {
            .grid-form {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media (max-width: 780px) {
            .topbar {
                height: 64px;
                padding: 0 14px;
            }

            .brand img {
                height: 34px;
                max-width: 110px;
            }

            .brand span {
                font-size: .95rem;
            }

            .menu-btn {
                display: block;
            }

            .layout {
                display: block;
                min-height: calc(100vh - 64px);
            }

            .sidebar {
                display: none;
                width: 100%;
                padding: 12px;
                border-right: 0;
                border-bottom: 1px solid var(--line);
                background: #07111f;
            }

            .sidebar.open {
                display: block;
            }

            .side-btn {
                min-height: 50px;
                margin-bottom: 7px;
                font-size: 1rem;
                padding: 13px 12px;
            }

            .side-btn:hover {
                transform: none;
            }

            .content {
                padding: 14px;
            }

            .page-header,
            .card {
                padding: 14px;
            }

            .page-header h1 {
                font-size: 1.22rem;
            }

            .grid-form {
                grid-template-columns: 1fr;
            }

            .table-container {
                display: none;
            }

            .mobile-list {
                display: flex;
            }

            .modal-content {
                padding: 18px;
                border-radius: 18px;
            }

            .modal-actions {
                flex-direction: column;
            }

            .user-actions {
                flex-direction: column;
            }

            .user-actions .btn,
            .user-actions form {
                width: 100%;
            }

            .user-actions form .btn {
                width: 100%;
            }
        }

        @media (max-width: 430px) {
            .brand span {
                display: none;
            }
        }
    </style>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<?php
$vnHeadExtra = ob_get_clean();
vn_ui_shell_start('Usuários', 'usuarios', ['head_extra' => $vnHeadExtra, 'legacy' => 'admin']);
?>
<div class="content">
        <div class="page-header">
            <h1>Gerenciamento de usuários</h1>
            <p>Cadastre, edite e exclua usuários do sistema.</p>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= esc($success) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-error"><i class="fas fa-times-circle"></i> <?= $error ?></div>
        <?php endif; ?>

        <?php if (!$temIdTec): ?>
            <div class="alert alert-error">
                A coluna <strong>id_tec</strong> não existe na tabela <strong>admins</strong>. O campo não será salvo até criar essa coluna.
            </div>
        <?php endif; ?>

        <?php if ($temClienteId && !clienteIdAceitaLista($tipoClienteId)): ?>
            <div class="alert alert-error">
                A coluna <strong>cliente_id</strong> não aceita vários IDs. Execute:
                <strong>ALTER TABLE admins MODIFY cliente_id TEXT NULL;</strong>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-title">
                <i class="fas fa-user-plus"></i>
                <span>Criar usuário</span>
            </div>

            <form method="POST" class="grid-form" autocomplete="off">
                <div class="field-group">
                    <label>Login</label>
                    <input type="text" name="login" required>
                </div>

                <div class="field-group">
                    <label>Senha</label>
                    <input type="password" name="senha" required>
                </div>

                <div class="field-group">
                    <label>Cliente (opcional)</label>
                    <?php renderSeletorClientes('cliente_id', 'cliente_id', '', $clientesSeletor); ?>
                    <span class="hint"><?= !empty($clientesSeletor) ? 'Pode deixar vazio. Escolha o cliente pelo nome; dá para escolher mais de um.' : 'Pode deixar vazio. Use um ou vários IDs separados por vírgula, espaço, ponto e vírgula ou barra.' ?></span>
                </div>

                <?php if ($temPdfMarca): ?>
                <div class="field-group">
                    <label>PDF da OS que o cliente recebe</label>
                    <select name="pdf_marca">
                        <?php foreach ($marcasPdf as $k => $rot): ?><option value="<?= esc($k) ?>"><?= esc($rot) ?></option><?php endforeach; ?>
                    </select>
                    <span class="hint">Vale para usuário do tipo cliente: é o modelo (logo, cores e dados) do PDF que ele baixa na área dele. "Automática" usa VN System para CFTV e Expresso para serralheria.</span>
                </div>
                <?php endif; ?>

                <div class="field-group">
                    <label>ID Técnico (opcional)</label>
                    <?php renderCampoTecnicoLocal('id_tec', 'id_tec', '', $listaTecnicos, $temIdTec); ?>
                    <span class="hint">Digite o ID técnico ou escolha uma sugestão local.</span>
                </div>

                <div class="field-group">
                    <label>Cargo <?= $colCargo === '' ? '(não encontrado na tabela)' : '' ?></label>
                    <select name="cargo" <?= $colCargo === '' ? 'disabled' : '' ?>>
                        <option value="funcionario">funcionario</option>
                        <option value="admin">admin</option>
                        <option value="cliente">cliente</option>
                        <option value="colaborador">colaborador</option>
                    </select>
                </div>

                <button type="submit" name="btn_criar" class="btn btn-primary">Cadastrar</button>
            </form>
        </div>

        <div class="card">
            <div class="card-title">
                <i class="fas fa-list-ul"></i>
                <span>Lista de acessos</span>
            </div>

            <div class="table-container">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Usuário</th>
                            <th>Cliente</th>
                            <th>ID Tec</th>
                            <th>Cargo</th>
                            <th>Tipo</th>
                            <th>Ações</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php if (!empty($admins)): foreach ($admins as $adm):
                        $registroId = $adm[$colId] ?? 0;
                        $clienteId = $temClienteId ? trim((string)($adm['cliente_id'] ?? '')) : '';
                        $idTec = $temIdTec ? ($adm['id_tec'] ?? '') : '';
                        $cargo = $colCargo !== '' ? ($adm[$colCargo] ?? '-') : '-';
                        $pdfMarca = $temPdfMarca ? (pdfMarcaValida($adm['pdf_marca'] ?? '', $marcasPdf) ?? '') : '';
                        $temVinculo = ($clienteId !== '' && $clienteId !== null) || ($idTec !== '' && $idTec !== null);
                    ?>
                        <tr>
                            <td>#<?= (int)$registroId ?></td>
                            <td class="login-name"><?= esc($adm[$colLogin] ?? '') ?></td>
                            <td class="ids-cell"><?= $clienteId !== '' ? esc(nomesDosClientes($clienteId, $nomesClientes)) : '-' ?><?php if ($pdfMarca !== ''): ?><br><small>PDF: <?= esc($marcasPdf[$pdfMarca]) ?></small><?php endif; ?></td>
                            <td><?= ($idTec !== '' && $idTec !== null) ? (int)$idTec : '-' ?></td>
                            <td><?= esc($cargo) ?></td>
                            <td>
                                <?php if ($temVinculo): ?>
                                    <span class="badge badge-cliente"><i class="fas fa-link"></i> Vinculado</span>
                                <?php else: ?>
                                    <span class="badge badge-admin"><i class="fas fa-shield-alt"></i> Acesso total</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="actions-inline">
                                    <button
                                        type="button"
                                        class="btn btn-secondary btn-icon"
                                        data-id="<?= (int)$registroId ?>"
                                        data-login="<?= esc($adm[$colLogin] ?? '') ?>"
                                        data-cliente-id="<?= esc((string)$clienteId) ?>"
                                        data-pdf-marca="<?= esc($pdfMarca) ?>"
                                        data-id-tec="<?= esc((string)$idTec) ?>"
                                        data-cargo="<?= esc((string)$cargo) ?>"
                                        onclick="abrirEdicao(this)"
                                        title="Editar"
                                    >
                                        <i class="fas fa-edit"></i>
                                    </button>

                                    <form method="POST" data-confirm="Tem certeza que deseja excluir este usuário?" data-danger>
                                        <input type="hidden" name="id_excluir" value="<?= (int)$registroId ?>">
                                        <button type="submit" name="btn_excluir" class="btn btn-danger btn-icon" title="Excluir">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; else: ?>
                        <tr>
                            <td colspan="7" style="color:var(--text-soft);">Nenhum usuário encontrado.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="table-help">
                O campo Cliente é opcional. Quando usado, aceita mais de um cliente no mesmo usuário.
            </div>

            <div class="mobile-list">
            <?php if (!empty($admins)): foreach ($admins as $adm):
                $registroId = $adm[$colId] ?? 0;
                $clienteId = $temClienteId ? trim((string)($adm['cliente_id'] ?? '')) : '';
                $idTec = $temIdTec ? ($adm['id_tec'] ?? '') : '';
                $cargo = $colCargo !== '' ? ($adm[$colCargo] ?? '-') : '-';
                $pdfMarca = $temPdfMarca ? (pdfMarcaValida($adm['pdf_marca'] ?? '', $marcasPdf) ?? '') : '';
                $temVinculo = ($clienteId !== '' && $clienteId !== null) || ($idTec !== '' && $idTec !== null);
            ?>
                <div class="user-card">
                    <div class="user-card-top">
                        <div>
                            <h3><?= esc($adm[$colLogin] ?? '') ?></h3>
                            <div style="color:var(--text-soft);font-size:.88rem;">ID #<?= (int)$registroId ?></div>
                        </div>

                        <?php if ($temVinculo): ?>
                            <span class="badge badge-cliente"><i class="fas fa-link"></i> Vinculado</span>
                        <?php else: ?>
                            <span class="badge badge-admin"><i class="fas fa-shield-alt"></i> Total</span>
                        <?php endif; ?>
                    </div>

                    <div class="user-meta">
                        <div><strong>Cliente:</strong> <?= $clienteId !== '' ? esc(nomesDosClientes($clienteId, $nomesClientes)) : '-' ?></div>
                        <?php if ($pdfMarca !== ''): ?><div><strong>PDF do cliente:</strong> <?= esc($marcasPdf[$pdfMarca]) ?></div><?php endif; ?>
                        <div><strong>ID Tec:</strong> <?= ($idTec !== '' && $idTec !== null) ? (int)$idTec : '-' ?></div>
                        <div><strong>Cargo:</strong> <?= esc($cargo) ?></div>
                    </div>

                    <div class="user-actions">
                        <button
                            type="button"
                            class="btn btn-secondary"
                            data-id="<?= (int)$registroId ?>"
                            data-login="<?= esc($adm[$colLogin] ?? '') ?>"
                            data-cliente-id="<?= esc((string)$clienteId) ?>"
                            data-pdf-marca="<?= esc($pdfMarca) ?>"
                            data-id-tec="<?= esc((string)$idTec) ?>"
                            data-cargo="<?= esc((string)$cargo) ?>"
                            onclick="abrirEdicao(this)"
                        >
                            <i class="fas fa-edit"></i> Editar
                        </button>

                        <form method="POST" data-confirm="Tem certeza que deseja excluir este usuário?" data-danger>
                            <input type="hidden" name="id_excluir" value="<?= (int)$registroId ?>">
                            <button type="submit" name="btn_excluir" class="btn btn-danger">
                                <i class="fas fa-trash"></i> Excluir
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; else: ?>
                <div style="color:var(--text-soft);">Nenhum usuário encontrado.</div>
            <?php endif; ?>
            </div>
        </div>
    </div>

<div id="modalEdit" class="modal">
    <div class="modal-content">
        <div class="modal-top">
            <h3><i class="fas fa-user-edit"></i> Editar usuário</h3>
            <span class="close-modal" onclick="fecharEdicao()">&times;</span>
        </div>

        <form method="POST" autocomplete="off">
            <input type="hidden" name="id_edit" id="id_edit">

            <label>Login</label>
            <input type="text" name="login_edit" id="login_edit" required style="margin-bottom:15px;">

            <label>Nova senha (deixe vazio para manter)</label>
            <input type="password" name="senha_edit" id="senha_edit" placeholder="******" style="margin-bottom:15px;">

            <label>Cliente (opcional)</label>
            <?php renderSeletorClientes('cliente_id_edit', 'cliente_id_edit', '', $clientesSeletor); ?>
            <span class="hint" style="margin-bottom:15px;"><?= !empty($clientesSeletor) ? 'Pode deixar vazio. Escolha o cliente pelo nome; dá para escolher mais de um.' : 'Pode deixar vazio ou editar vários IDs no mesmo campo.' ?></span>

            <?php if ($temPdfMarca): ?>
            <label>PDF da OS que o cliente recebe</label>
            <select name="pdf_marca_edit" id="pdf_marca_edit" style="margin-bottom:6px;">
                <?php foreach ($marcasPdf as $k => $rot): ?><option value="<?= esc($k) ?>"><?= esc($rot) ?></option><?php endforeach; ?>
            </select>
            <span class="hint" style="margin-bottom:15px;">Modelo (logo, cores e dados) do PDF que o cliente baixa na área dele.</span>
            <?php endif; ?>

            <label>ID Técnico (opcional)</label>
            <?php renderCampoTecnicoLocal('id_tec_edit', 'id_tec_edit', '', $listaTecnicos, $temIdTec); ?>
            <span class="hint" style="margin-bottom:15px;">Digite o ID técnico ou escolha uma sugestão local.</span>

            <label>Cargo <?= $colCargo === '' ? '(não encontrado na tabela)' : '' ?></label>
            <select name="cargo_edit" id="cargo_edit" style="margin-bottom:8px;" <?= $colCargo === '' ? 'disabled' : '' ?>>
                <option value="funcionario">funcionario</option>
                <option value="admin">admin</option>
                <option value="cliente">cliente</option>
                <option value="colaborador">colaborador</option>
            </select>

            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="fecharEdicao()">Cancelar</button>
                <button type="submit" name="btn_editar" class="btn btn-primary">Salvar alterações</button>
            </div>
        </form>
    </div>
</div>

<script>
function abrirEdicao(botao) {
    document.getElementById('id_edit').value = botao.getAttribute('data-id') || '';
    document.getElementById('login_edit').value = botao.getAttribute('data-login') || '';
    document.getElementById('cliente_id_edit').value = botao.getAttribute('data-cliente-id') || '';
    if (window.cliSelAtualizar) window.cliSelAtualizar(document.getElementById('cliente_id_edit'));

    const campoPdfMarca = document.getElementById('pdf_marca_edit');

    if (campoPdfMarca) {
        campoPdfMarca.value = botao.getAttribute('data-pdf-marca') || '';
    }

    const campoIdTec = document.getElementById('id_tec_edit');

    if (campoIdTec) {
        campoIdTec.value = botao.getAttribute('data-id-tec') || '';
    }

    const campoCargo = document.getElementById('cargo_edit');

    if (campoCargo) {
        campoCargo.value = botao.getAttribute('data-cargo') || 'funcionario';
    }

    document.getElementById('senha_edit').value = '';
    document.getElementById('modalEdit').style.display = 'flex';
}

function fecharEdicao() {
    document.getElementById('modalEdit').style.display = 'none';
}

window.addEventListener('click', function(event) {
    const modal = document.getElementById('modalEdit');

    if (event.target === modal) {
        fecharEdicao();
    }
});
</script>
<?php if (!empty($clientesSeletor)): ?>
<style>
    .cli-sel { display: flex; flex-direction: column; gap: 8px; align-items: flex-start; }
    .cli-chips { display: flex; flex-wrap: wrap; gap: 6px; max-width: 100%; }
    .cli-chips:empty { display: none; }
    .cli-chip { display: inline-flex; align-items: center; gap: 4px; max-width: 100%; padding: 6px 4px 6px 12px; border-radius: 999px; border: 1px solid var(--line, rgba(59,130,246,.35)); background: rgba(59,130,246,.14); color: var(--text, #fff); font-size: .86rem; font-weight: 700; }
    .cli-chip span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 60vw; }
    .cli-chip.sem { background: rgba(248,113,113,.14); border-color: rgba(248,113,113,.4); }
    .cli-chip button { flex: 0 0 auto; width: 30px; height: 30px; border: 0; border-radius: 50%; background: transparent; color: inherit; font-size: 1.15rem; line-height: 1; cursor: pointer; }
    .cli-chip button:hover { background: rgba(148,163,184,.25); }
    .cli-abrir { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 46px; padding: 0 16px; border-radius: 12px; border: 1px dashed var(--blue, #3b82f6); background: transparent; color: var(--blue, #3b82f6); font: inherit; font-weight: 800; font-size: .92rem; cursor: pointer; }
    .cli-abrir:hover { background: rgba(59,130,246,.12); }

    .cli-dlg { border: 0; padding: 0; margin: auto; position: fixed; inset: 0; overflow: hidden; width: min(560px, calc(100vw - 20px)); max-height: min(82vh, 680px); border-radius: 16px; background: var(--card, #0f172a); color: var(--text, #fff); box-shadow: 0 24px 70px rgba(2,6,23,.55); }
    .cli-dlg:not([open]) { display: none; }
    .cli-dlg[open] { display: flex; flex-direction: column; }
    .cli-dlg::backdrop { background: rgba(2,6,23,.62); backdrop-filter: blur(3px); }
    .cli-dlg * { box-sizing: border-box; }
    .cli-dlg-h { display: flex; align-items: center; gap: 8px; padding: 12px 8px 6px 18px; flex: 0 0 auto; }
    .cli-dlg-h strong { flex: 1; font-size: 1.05rem; font-weight: 800; }
    .cli-dlg-x { width: 46px; height: 46px; border: 0; border-radius: 12px; background: transparent; color: inherit; font-size: 1.7rem; line-height: 1; cursor: pointer; }
    .cli-dlg-busca { margin: 0 14px 6px; flex: 0 0 auto; }
    .cli-dlg .cli-dlg-inp { width: 100% !important; min-height: 50px; margin: 0 !important; padding: 0 14px !important; border-radius: 12px !important; font-size: 16px !important; background: var(--bg, #050810) !important; color: var(--text, #fff) !important; border: 1px solid var(--line, rgba(59,130,246,.35)) !important; }
    .cli-dlg-cont { padding: 2px 20px 6px; font-size: .78rem; font-weight: 700; color: var(--muted, #94a3b8); flex: 0 0 auto; }
    .cli-dlg-lista { list-style: none; margin: 0; padding: 0 8px 8px; flex: 1 1 auto; min-height: 0; overflow-y: auto; -webkit-overflow-scrolling: touch; overscroll-behavior: contain; }
    .cli-dlg-lista li[hidden] { display: none; }
    .cli-dlg-lista label { display: flex; align-items: center; gap: 12px; min-height: 54px; margin: 0; padding: 8px 12px; border-radius: 10px; cursor: pointer; text-transform: none; font-size: .95rem; font-weight: 600; color: inherit; }
    .cli-dlg-lista label:hover { background: rgba(59,130,246,.12); }
    .cli-dlg-lista input[type=checkbox] { flex: 0 0 auto; width: 22px !important; height: 22px; padding: 0 !important; margin: 0; accent-color: var(--blue, #3b82f6); }
    .cli-dlg-lista .t { display: flex; flex-direction: column; min-width: 0; }
    .cli-dlg-lista .t strong { font-weight: 700; overflow-wrap: anywhere; }
    .cli-dlg-lista .t small { color: var(--muted, #94a3b8); font-weight: 600; }
    .cli-dlg-vazio { padding: 22px 18px; text-align: center; color: var(--muted, #94a3b8); font-weight: 600; }
    .cli-dlg-foot { display: flex; gap: 8px; padding: 10px 14px calc(12px + env(safe-area-inset-bottom, 0px)); border-top: 1px solid var(--line2, rgba(255,255,255,.1)); flex: 0 0 auto; }
    .cli-dlg-foot .btn { flex: 1; }
    @media (max-width: 600px) { .cli-dlg { width: calc(100vw - 12px); max-height: 90vh; } }
</style>

<dialog class="cli-dlg" id="cliDlg" aria-labelledby="cliDlgTitulo">
    <div class="cli-dlg-h">
        <strong id="cliDlgTitulo">Selecionar cliente</strong>
        <button type="button" class="cli-dlg-x" data-cli-fechar aria-label="Fechar">&times;</button>
    </div>
    <div class="cli-dlg-busca"><input type="search" class="cli-dlg-inp" id="cliDlgBusca" placeholder="Buscar cliente pelo nome ou telefone" autocomplete="off" aria-label="Buscar cliente"></div>
    <div class="cli-dlg-cont" id="cliDlgCont" aria-live="polite"></div>
    <ul class="cli-dlg-lista" id="cliDlgLista"></ul>
    <div class="cli-dlg-vazio" id="cliDlgVazio" hidden>Nenhum cliente encontrado.</div>
    <div class="cli-dlg-foot">
        <button type="button" class="btn btn-secondary" data-cli-limpar>Limpar</button>
        <button type="button" class="btn btn-primary" data-cli-concluir>Concluir</button>
    </div>
</dialog>

<script>
(function () {
    var CLIENTES = <?= json_encode($clientesSeletor, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var porId = {};
    CLIENTES.forEach(function (c) { porId[c.id] = c; });

    var dlg = document.getElementById('cliDlg');
    var busca = document.getElementById('cliDlgBusca');
    var lista = document.getElementById('cliDlgLista');
    var cont = document.getElementById('cliDlgCont');
    var vazio = document.getElementById('cliDlgVazio');
    var campo = null;            // <input hidden> do campo que está escolhendo
    var marcados = {};           // id -> true (escolha em andamento na janela)

    function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
    function idsDe(txt) {
        var vistos = {}, r = [];
        String(txt || '').split(/[^0-9]+/).forEach(function (p) {
            var n = parseInt(p, 10);
            if (n > 0 && !vistos[n]) { vistos[n] = true; r.push(n); }
        });
        return r.sort(function (a, b) { return a - b; });
    }

    /* chips (nomes) + rótulo do botão de um campo */
    function desenhar(hidden) {
        var box = hidden.closest('[data-cli-sel]');
        if (!box) return;
        var chips = box.querySelector('[data-cli-chips]');
        var rot = box.querySelector('[data-cli-rotulo]');
        var ids = idsDe(hidden.value);
        chips.innerHTML = '';
        ids.forEach(function (id) {
            var c = porId[id];
            var chip = document.createElement('span');
            chip.className = 'cli-chip' + (c ? '' : ' sem');
            var t = document.createElement('span');
            t.textContent = c ? c.nome : '#' + id + ' (cliente não encontrado)';
            var x = document.createElement('button');
            x.type = 'button';
            x.setAttribute('aria-label', 'Tirar ' + (c ? c.nome : '#' + id));
            x.textContent = '×';
            x.addEventListener('click', function () {
                hidden.value = idsDe(hidden.value).filter(function (n) { return n !== id; }).join(',');
                desenhar(hidden);
            });
            chip.appendChild(t);
            chip.appendChild(x);
            chips.appendChild(chip);
        });
        rot.textContent = ids.length ? 'Mudar clientes' : 'Selecionar cliente';
    }

    function contar() {
        var n = Object.keys(marcados).length;
        cont.textContent = n === 0 ? 'Nenhum cliente escolhido' : (n === 1 ? '1 cliente escolhido' : n + ' clientes escolhidos');
    }

    function filtrar() {
        var termo = norm(busca.value).trim();
        var visiveis = 0;
        Array.prototype.forEach.call(lista.children, function (li) {
            var mostra = termo === '' || norm(li.getAttribute('data-busca')).indexOf(termo) !== -1;
            li.hidden = !mostra;
            if (mostra) visiveis++;
        });
        vazio.hidden = visiveis > 0;
    }

    function montarLista() {
        if (lista.children.length) return;
        var frag = document.createDocumentFragment();
        CLIENTES.forEach(function (c) {
            var li = document.createElement('li');
            li.setAttribute('data-id', c.id);
            li.setAttribute('data-busca', c.nome + ' ' + c.tel);
            var lb = document.createElement('label');
            var cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.value = c.id;
            cb.addEventListener('change', function () {
                if (cb.checked) marcados[c.id] = true; else delete marcados[c.id];
                contar();
            });
            var t = document.createElement('span');
            t.className = 't';
            var n = document.createElement('strong');
            n.textContent = c.nome;
            t.appendChild(n);
            if (c.tel) { var s = document.createElement('small'); s.textContent = c.tel; t.appendChild(s); }
            lb.appendChild(cb);
            lb.appendChild(t);
            li.appendChild(lb);
            frag.appendChild(li);
        });
        lista.appendChild(frag);
    }

    function abrir(hidden) {
        campo = hidden;
        montarLista();
        marcados = {};
        idsDe(hidden.value).forEach(function (id) { marcados[id] = true; });
        Array.prototype.forEach.call(lista.querySelectorAll('input[type=checkbox]'), function (cb) { cb.checked = !!marcados[cb.value]; });
        busca.value = '';
        filtrar();
        contar();
        if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', 'open');
        lista.scrollTop = 0;
    }

    function fechar() { if (dlg.open) { try { dlg.close(); } catch (e) { dlg.removeAttribute('open'); } } campo = null; }

    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-cli-abrir]') : null;
        if (!b) return;
        var hidden = b.closest('[data-cli-sel]').querySelector('[data-cli-valor]');
        abrir(hidden);
    });
    busca.addEventListener('input', filtrar);
    dlg.addEventListener('click', function (e) {
        if (e.target === dlg) { fechar(); return; }
        var t = e.target.closest ? e.target.closest('button') : null;
        if (!t) return;
        if (t.hasAttribute('data-cli-fechar')) fechar();
        else if (t.hasAttribute('data-cli-limpar')) {
            marcados = {};
            Array.prototype.forEach.call(lista.querySelectorAll('input[type=checkbox]'), function (cb) { cb.checked = false; });
            contar();
        } else if (t.hasAttribute('data-cli-concluir')) {
            if (campo) {
                campo.value = Object.keys(marcados).map(Number).sort(function (a, b) { return a - b; }).join(',');
                desenhar(campo);
            }
            fechar();
        }
    });

    window.cliSelAtualizar = desenhar;
    Array.prototype.forEach.call(document.querySelectorAll('[data-cli-valor]'), desenhar);
})();
</script>
<?php endif; ?>
<?php vn_ui_shell_end('usuarios'); ?>
