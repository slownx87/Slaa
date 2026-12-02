<?php
require_once __DIR__ . '/_vn_security.php'; // sessão/cookie/permissões antes do session_start()
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('America/Sao_Paulo');
function vn_pc_now_sp(): string { return date('Y-m-d H:i:s'); }

if (
    !isset($_SESSION['cargo']) ||
    !in_array(strtolower(trim((string)$_SESSION['cargo'])), ['cliente', 'admin'], true)
) {
    header("Location: login.php");
    exit;
}

require_once __DIR__ . "/config.php";
if (is_file(__DIR__ . "/auth.php")) { require_once __DIR__ . "/auth.php"; }

$pagina_atual = basename($_SERVER['PHP_SELF']);
$cargoLogado = strtolower(trim((string)($_SESSION['cargo'] ?? '')));
$nome_usuario = $_SESSION['admin'] ?? ($_SESSION['nome'] ?? "Usuário");

$cliente_id_sessao_raw = $_SESSION['cliente_id'] ?? '';

$successMsg = "";
$erroMsg = "";
$debugMsg = "";

$nomeClientesTexto = "Cliente não localizado";

$ordens = [];
$abertas = [];
$andamento = [];
$finalizadas = [];
$canceladas = [];
$diagnosticoOs = [];
$colunasClienteUsadas = [];

/* =====================================================
   BANCO DE DADOS
===================================================== */

function vn_page_db()
{
    global $conn, $mysqli, $pdo, $conexao;

    if (function_exists('db')) {
        try {
            $d = db();
            if ($d instanceof PDO || $d instanceof mysqli) return $d;
        } catch (Throwable $e) {
            /* continua tentando conexões globais */
        }
    }

    if (isset($pdo) && $pdo instanceof PDO) return $pdo;
    if (isset($conn) && $conn instanceof mysqli) return $conn;
    if (isset($mysqli) && $mysqli instanceof mysqli) return $mysqli;
    if (isset($conexao) && $conexao instanceof mysqli) return $conexao;

    throw new Exception("Não encontrei a conexão com o banco. Verifique o arquivo config.php.");
}

function dbIsPdo()
{
    return vn_page_db() instanceof PDO;
}

function bindMysqliParams($stmt, $params)
{
    if (empty($params)) return;

    $types = "";
    $values = [];

    foreach ($params as $p) {
        if (is_int($p)) {
            $types .= "i";
        } elseif (is_float($p)) {
            $types .= "d";
        } else {
            $types .= "s";
        }

        $values[] = $p;
    }

    $bind = [];
    $bind[] = $types;

    foreach ($values as $k => $v) {
        $bind[] = &$values[$k];
    }

    call_user_func_array([$stmt, 'bind_param'], $bind);
}

function dbQuery($sql, $params = [])
{
    $database = vn_page_db();

    if ($database instanceof PDO) {
        $stmt = $database->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    $stmt = $database->prepare($sql);

    if (!$stmt) {
        throw new Exception(vn_sql_error_msg('prepare', (string)$database->error, (string)$sql));
    }

    bindMysqliParams($stmt, $params);

    if (!$stmt->execute()) {
        throw new Exception(vn_sql_error_msg('execute', (string)$stmt->error, (string)$sql));
    }

    return $stmt;
}

function dbFetch($sql, $params = [])
{
    $stmt = dbQuery($sql, $params);

    if (dbIsPdo()) {
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $row ?: null;
}

function dbFetchAll($sql, $params = [])
{
    $stmt = dbQuery($sql, $params);

    if (dbIsPdo()) {
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $result = $stmt->get_result();
    $rows = [];

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    $stmt->close();
    return $rows;
}

function dbAffected($sql, $params = [])
{
    $database = vn_page_db();

    if ($database instanceof PDO) {
        $stmt = $database->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    $stmt = dbQuery($sql, $params);
    $affected = $stmt->affected_rows;
    $stmt->close();

    return $affected;
}

function databaseName()
{
    $database = vn_page_db();

    if ($database instanceof PDO) {
        $stmt = $database->query("SELECT DATABASE() AS dbname");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row['dbname'] ?? '';
    }

    $result = $database->query("SELECT DATABASE() AS dbname");

    if (!$result) {
        throw new Exception("Erro ao identificar banco atual: " . $database->error);
    }

    $row = $result->fetch_assoc();
    return $row['dbname'] ?? '';
}

function tableExists($table)
{
    $dbName = databaseName();

    $row = dbFetch("
        SELECT TABLE_NAME
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = ?
          AND TABLE_NAME = ?
        LIMIT 1
    ", [$dbName, $table]);

    return !empty($row);
}

function columnExists($table, $column)
{
    $dbName = databaseName();

    $row = dbFetch("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = ?
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ", [$dbName, $table, $column]);

    return !empty($row);
}

function getColumns($table)
{
    $dbName = databaseName();

    $rows = dbFetchAll("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = ?
          AND TABLE_NAME = ?
        ORDER BY ORDINAL_POSITION ASC
    ", [$dbName, $table]);

    $cols = [];

    foreach ($rows as $row) {
        $cols[] = $row['COLUMN_NAME'];
    }

    return $cols;
}

/* =====================================================
   HELPERS
===================================================== */

if (!function_exists('h')) { function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }

function clean($v)
{
    $v = trim((string)$v);
    $v = preg_replace('/\s+/', ' ', $v);
    return $v;
}

function lowerSafe($v)
{
    $v = clean($v);

    if (function_exists('mb_strtolower')) {
        return mb_strtolower($v, 'UTF-8');
    }

    return strtolower($v);
}

function pick($row, $keys, $default = '')
{
    foreach ($keys as $key) {
        if (isset($row[$key]) && $row[$key] !== null && $row[$key] !== '') {
            return $row[$key];
        }
    }

    return $default;
}

function formatarDataBr($valor)
{
    $valor = trim((string)$valor);

    if ($valor === '' || $valor === '0000-00-00' || $valor === '0000-00-00 00:00:00') {
        return 'Não informado';
    }

    try {
        $dt = new DateTime($valor);

        if (strlen($valor) <= 10) {
            return $dt->format('d/m/Y');
        }

        return $dt->format('d/m/Y H:i');
    } catch (Exception $e) {
        return $valor;
    }
}

function moedaBr($valor)
{
    if ($valor === null || $valor === '') {
        return 'R$ 0,00';
    }

    return 'R$ ' . number_format((float)$valor, 2, ',', '.');
}

function extrairIdsClientesSessao($valor)
{
    $ids = [];

    if (is_array($valor)) {
        foreach ($valor as $item) {
            $ids = array_merge($ids, extrairIdsClientesSessao($item));
        }
    } else {
        $texto = trim((string)$valor);

        if ($texto !== '') {
            $partes = preg_split('/[^0-9]+/', $texto);

            foreach ($partes as $parte) {
                $parte = trim((string)$parte);

                if ($parte !== '' && ctype_digit($parte)) {
                    $ids[] = (int)$parte;
                }
            }
        }
    }

    $ids = array_filter($ids, static function ($id) {
        return (int)$id > 0;
    });

    $ids = array_values(array_unique(array_map('intval', $ids)));
    sort($ids);

    return $ids;
}

/* =====================================================
   STATUS LOCAL
===================================================== */

function mapearStatusLocal($statusBruto)
{
    $statusOriginal = clean($statusBruto);
    $status = lowerSafe($statusOriginal);

    $abertos = ['aberta', 'aberto', 'em aberto', 'agendado', 'novo'];
    $andamentos = ['em_andamento', 'andamento', 'em andamento'];
    $finalizados = ['finalizada', 'finalizado', 'atendido', 'aprovado', 'concluído', 'concluido', 'concluída', 'concluida', 'encerrado', 'encerrada'];
    $cancelados = ['cancelada', 'cancelado'];

    if (in_array($status, $abertos, true)) {
        return ['aberta', 'Aberta', 'status-aberto'];
    }

    if (in_array($status, $andamentos, true)) {
        return ['em_andamento', 'Em andamento', 'status-andamento'];
    }

    if (in_array($status, $finalizados, true)) {
        return ['finalizada', 'Finalizada', 'status-finalizado'];
    }

    if (in_array($status, $cancelados, true)) {
        return ['cancelada', 'Cancelada', 'status-cancelado'];
    }

    return ['aberta', $statusOriginal !== '' ? $statusOriginal : 'Aberta', 'status-aberto'];
}

/* =====================================================
   CLIENTES DA SESSÃO
===================================================== */

function buscarTextoClientesPorIds($idsClientes)
{
    if (empty($idsClientes)) {
        return 'Nenhum cliente vinculado na sessão.';
    }

    if (!tableExists('clientes') || !columnExists('clientes', 'id')) {
        return 'IDs vinculados: ' . implode(', ', $idsClientes);
    }

    if (!columnExists('clientes', 'nome')) {
        return 'IDs vinculados: ' . implode(', ', $idsClientes);
    }

    $placeholders = implode(',', array_fill(0, count($idsClientes), '?'));

    $rows = dbFetchAll("
        SELECT id, nome
        FROM clientes
        WHERE id IN ($placeholders)
        ORDER BY nome ASC
    ", $idsClientes);

    $nomes = [];

    foreach ($rows as $row) {
        $nome = clean($row['nome'] ?? '');

        if ($nome !== '') {
            $nomes[] = $nome;
        }
    }

    if (empty($nomes)) {
        return 'IDs vinculados: ' . implode(', ', $idsClientes);
    }

    return implode(' • ', $nomes);
}

/* =====================================================
   COLUNAS DE CLIENTE DA OS
   NÃO USA API. NÃO USA VHSYS.
   Procura apenas colunas locais possíveis.
===================================================== */

function detectarColunasClienteOS()
{
    if (!tableExists('ordens_servico')) {
        return [];
    }

    $possiveis = [
        'cliente_id',
        'id_cliente',
        'cliente',
        'idcliente',
        'cod_cliente',
        'codigo_cliente'
    ];

    $existentes = [];

    foreach ($possiveis as $col) {
        if (columnExists('ordens_servico', $col)) {
            $existentes[] = $col;
        }
    }

    return $existentes;
}

/* =====================================================
   ORDENS DO BANCO LOCAL
===================================================== */

function montarSelectOrdensBase()
{
    $select = "os.*";
    $joins = "";

    if (tableExists('clientes') && columnExists('clientes', 'id')) {
        $nomeCol = columnExists('clientes', 'nome') ? "c.nome" : "NULL";

        if (columnExists('ordens_servico', 'cliente_id')) {
            $select .= ", {$nomeCol} AS cliente_nome_db";
            $joins .= " LEFT JOIN clientes c ON c.id = os.cliente_id ";
        } else {
            $select .= ", NULL AS cliente_nome_db";
        }
    } else {
        $select .= ", NULL AS cliente_nome_db";
    }

    if (tableExists('enderecos_clientes') && columnExists('ordens_servico', 'endereco_id') && columnExists('enderecos_clientes', 'id')) {
        $partesEnd = [];
        foreach (['endereco' => 'endereco_db', 'numero' => 'numero_db', 'bairro' => 'bairro_db', 'cidade' => 'cidade_db', 'uf' => 'uf_db', 'cep' => 'cep_db', 'referencia' => 'referencia_db'] as $colEnd => $apelidoEnd) {
            $partesEnd[] = columnExists('enderecos_clientes', $colEnd) ? "e.`{$colEnd}` AS {$apelidoEnd}" : "NULL AS {$apelidoEnd}";
        }
        $select .= ", " . implode(", ", $partesEnd);
        $joins .= " LEFT JOIN enderecos_clientes e ON e.id = os.endereco_id ";
    } else {
        $select .= ",
            NULL AS endereco_db,
            NULL AS numero_db,
            NULL AS bairro_db,
            NULL AS cidade_db,
            NULL AS uf_db,
            NULL AS cep_db,
            NULL AS referencia_db
        ";
    }

    if (tableExists('admins') && columnExists('ordens_servico', 'tecnico_admin_id') && columnExists('admins', 'id')) {
        $tecNome = columnExists('admins', 'nome') ? "a.nome" : "NULL";
        $tecUsuario = columnExists('admins', 'usuario') ? "a.usuario" : "NULL";
        $select .= ", {$tecNome} AS tecnico_nome_db, {$tecUsuario} AS tecnico_usuario_db";
        $joins .= " LEFT JOIN admins a ON a.id = os.tecnico_admin_id ";
    } else {
        $select .= ", NULL AS tecnico_nome_db, NULL AS tecnico_usuario_db";
    }

    return [$select, $joins];
}

function montarOrderOrdens()
{
    $orderParts = [];

    if (columnExists('ordens_servico', 'data_abertura')) {
        $orderParts[] = "os.data_abertura DESC";
    }

    if (columnExists('ordens_servico', 'data_pedido')) {
        $orderParts[] = "os.data_pedido DESC";
    }

    if (columnExists('ordens_servico', 'criado_em')) {
        $orderParts[] = "os.criado_em DESC";
    }

    $orderParts[] = "os.id DESC";

    return implode(", ", $orderParts);
}

function montarWhereClienteLocal($idsClientes, $colunasCliente, &$params)
{
    if (empty($idsClientes) || empty($colunasCliente)) {
        return " AND 1 = 0 ";
    }

    $sub = [];

    foreach ($colunasCliente as $col) {
        $sub[] = "os.`{$col}` IN (" . implode(',', array_fill(0, count($idsClientes), '?')) . ")";
        $params = array_merge($params, $idsClientes);
    }

    return " AND (" . implode(" OR ", $sub) . ") ";
}

function dataCurtaBr($valor)
{
    $valor = trim((string)$valor);

    if ($valor === '' || strpos($valor, '0000-00-00') === 0) {
        return '';
    }

    try {
        return (new DateTime($valor))->format('d/m/Y');
    } catch (Exception $e) {
        return '';
    }
}

/*
   O que o cliente enxerga de cada OS. Ficam de fora (de propósito): valores, custos, anotações internas, prioridade,
   quem cadastrou, ids do sistema e login do técnico. Campo vazio fica vazio (a tela só mostra o que tem).
*/
function normalizarListaOrdens($rows)
{
    $lista = [];

    foreach ($rows as $row) {
        [$statusLocal, $statusLabel, $statusClass] = mapearStatusLocal(pick($row, ['status'], 'aberta'));

        $cliente = clean(pick($row, ['cliente_nome_db', 'nome_cliente', 'cliente_nome'], ''));

        $endereco = clean(pick($row, ['referencia_ordem', 'endereco'], ''));

        if ($endereco === '') {
            $partesEnd = [];

            $rua = clean(pick($row, ['endereco_db'], ''));
            $numero = clean(pick($row, ['numero_db'], ''));
            $bairro = clean(pick($row, ['bairro_db'], ''));
            $cidade = clean(pick($row, ['cidade_db'], ''));

            if ($rua !== '') {
                $partesEnd[] = $numero !== '' ? $rua . ', ' . $numero : $rua;
            }

            if ($bairro !== '') $partesEnd[] = $bairro;
            if ($cidade !== '') $partesEnd[] = $cidade;

            $endereco = implode(' - ', $partesEnd);
        }

        $tecnico = clean(pick($row, ['tecnico_nome_db', 'tecnico_nome', 'funcionario_nome', 'nome_tecnico'], ''));

        $codigo = clean(pick($row, ['codigo_os'], ''));

        if ($codigo === '') {
            $codigo = 'OS #' . ($row['id'] ?? '');
        }

        $pedido = clean(pick($row, ['problema_relatado_cliente', 'problema_ordem', 'problema', 'titulo'], ''));
        $realizado = clean(pick($row, ['servico_executado', 'laudo_ordem'], ''));
        $naoInf = static function ($v) {
            $v = clean($v);
            return in_array(lowerSafe($v), ['não informado', 'nao informado', '-', 'n/a'], true) ? '' : $v;
        };

        $lista[] = [
            'id' => (int)($row['id'] ?? 0),
            'codigo' => $codigo,
            'cliente' => $cliente,
            'endereco' => $endereco,
            'tecnico' => $tecnico,
            'pedido' => $pedido,
            'realizado' => $realizado,
            'equipamento' => $naoInf(pick($row, ['equipamento_ordem'], '')),
            'garantia' => $naoInf(pick($row, ['garantia_ordem'], '')),
            'obs_cliente' => $naoInf(pick($row, ['observacao_cliente'], '')),
            'tipo' => clean(pick($row, ['tipo_servico'], '')),
            'abertura' => dataCurtaBr(pick($row, ['data_abertura', 'data_pedido', 'criado_em'], '')),
            'finalizado_em' => dataCurtaBr(pick($row, ['data_finalizacao', 'data_realizacao'], '')),
            'status' => $statusLabel,
            'status_local' => $statusLocal,
            'statusCls' => $statusClass,
        ];
    }

    return $lista;
}

function listarOrdensBancoPorClientes($idsClientes, &$colunasClienteUsadas)
{
    if (!tableExists('ordens_servico')) {
        throw new Exception("Tabela ordens_servico não existe no banco.");
    }

    $colunasClienteUsadas = detectarColunasClienteOS();

    if (empty($colunasClienteUsadas)) {
        throw new Exception("A tabela ordens_servico não possui coluna local de cliente. Crie uma coluna cliente_id.");
    }

    [$select, $joins] = montarSelectOrdensBase();

    $params = [];
    $where = " WHERE 1 = 1 ";
    $where .= montarWhereClienteLocal($idsClientes, $colunasClienteUsadas, $params);

    $sql = "
        SELECT {$select}
        FROM ordens_servico os
        {$joins}
        {$where}
        ORDER BY " . montarOrderOrdens() . "
        LIMIT 1000
    ";

    $rows = dbFetchAll($sql, $params);

    return normalizarListaOrdens($rows);
}

function buscarDiagnosticoOs()
{
    if (!tableExists('ordens_servico')) {
        return [];
    }

    [$select, $joins] = montarSelectOrdensBase();

    $sql = "
        SELECT {$select}
        FROM ordens_servico os
        {$joins}
        ORDER BY " . montarOrderOrdens() . "
        LIMIT 10
    ";

    $rows = dbFetchAll($sql);
    return normalizarListaOrdens($rows);
}

/* =====================================================
   EXCLUSÃO LOCAL
===================================================== */

function cancelarOSLocal($osId, $idsClientes, $colunasCliente)
{
    // O cliente nunca apaga uma OS: só pode cancelar a solicitação que ainda está "aberta".
    $osId = (int)$osId;

    if ($osId <= 0) {
        throw new Exception("OS inválida.");
    }

    if (empty($idsClientes) || empty($colunasCliente)) {
        throw new Exception("Não foi possível confirmar a quem pertence esta OS.");
    }

    $sets = "status = ?";
    $params = ['cancelada'];

    if (columnExists('ordens_servico', 'atualizado_em')) {
        $sets .= ", atualizado_em = ?";
        $params[] = vn_pc_now_sp();
    }

    $params[] = $osId;
    $sub = [];

    foreach ($colunasCliente as $col) {
        $sub[] = "`{$col}` IN (" . implode(',', array_fill(0, count($idsClientes), '?')) . ")";
        $params = array_merge($params, $idsClientes);
    }

    $afetadas = dbAffected("
        UPDATE ordens_servico
        SET {$sets}
        WHERE id = ?
          AND status = 'aberta'
          AND (" . implode(" OR ", $sub) . ")
    ", $params);

    if ($afetadas <= 0) {
        throw new Exception("Só é possível cancelar solicitações que ainda não foram iniciadas.");
    }

    return "Solicitação cancelada com sucesso.";
}

/* =====================================================
   PDF DA OS (versão do cliente)
===================================================== */

/* Marca do PDF escolhida para este usuário em "Usuários" ('' = automática, pela categoria da OS). */
function marcaPdfDoUsuario()
{
    $uid = (int)($_SESSION['admin_id'] ?? ($_SESSION['id'] ?? 0));

    if ($uid <= 0 || !tableExists('admins') || !columnExists('admins', 'pdf_marca')) {
        return '';
    }

    $r = dbFetch("SELECT pdf_marca FROM admins WHERE id = ? LIMIT 1", [$uid]);

    return clean($r['pdf_marca'] ?? '');
}

/* Visita (atendimento) mais recente de cada OS: é dela que sai o PDF. [id da OS => id da visita] */
function mapaVisitasDasOS(array $ordens)
{
    if (empty($ordens) || !tableExists('os_visitas') || !columnExists('os_visitas', 'ordem_id_local')) {
        return [];
    }

    $ids = array_values(array_unique(array_map(static function ($o) { return (int)$o['id']; }, $ordens)));
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $rows = dbFetchAll("SELECT ordem_id_local, MAX(id) AS visita_id FROM os_visitas WHERE ordem_id_local IN ($ph) GROUP BY ordem_id_local", $ids);
    $mapa = [];

    foreach ($rows as $r) {
        $mapa[(int)$r['ordem_id_local']] = (int)$r['visita_id'];
    }

    return $mapa;
}

/* =====================================================
   PROCESSAMENTO
===================================================== */

$visitasPorOS = [];

try {
    if (!tableExists('ordens_servico')) {
        throw new Exception("A tabela ordens_servico não existe. Crie ou importe as OS primeiro.");
    }

    $idsClientesSessao = extrairIdsClientesSessao($cliente_id_sessao_raw);

    if (empty($idsClientesSessao)) {
        throw new Exception("Seu usuário ainda não está vinculado a um cliente. Fale com a VN System para liberar o acesso.");
    }

    $nomeClientesTexto = buscarTextoClientesPorIds($idsClientesSessao);
    $colunasClienteUsadas = detectarColunasClienteOS();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'cancelar_os') {
        $successMsg = cancelarOSLocal($_POST['id_os'] ?? 0, $idsClientesSessao, $colunasClienteUsadas);
    }

    $ordens = listarOrdensBancoPorClientes($idsClientesSessao, $colunasClienteUsadas);
    $visitasPorOS = mapaVisitasDasOS($ordens);

    foreach ($ordens as $k => $os) {
        // PDF só das OS finalizadas que têm atendimento registrado
        $ordens[$k]['visita_id'] = ($os['status_local'] === 'finalizada' && isset($visitasPorOS[(int)$os['id']])) ? $visitasPorOS[(int)$os['id']] : 0;
    }

    foreach ($ordens as $os) {
        if ($os['status_local'] === 'aberta') {
            $abertas[] = $os;
        } elseif ($os['status_local'] === 'em_andamento') {
            $andamento[] = $os;
        } elseif ($os['status_local'] === 'finalizada') {
            $finalizadas[] = $os;
        } elseif ($os['status_local'] === 'cancelada') {
            $canceladas[] = $os;
        } else {
            $abertas[] = $os;
        }
    }

    // Baixar o PDF: só de uma OS deste cliente (a lista acima já vem filtrada pelos clientes da sessão)
    if (isset($_GET['pdf'])) {
        $alvoPdf = null;

        foreach ($ordens as $os) {
            if ((int)$os['id'] === (int)$_GET['pdf'] && (int)$os['visita_id'] > 0) {
                $alvoPdf = $os;
                break;
            }
        }

        if (!$alvoPdf) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'PDF indisponível para esta OS.';
            exit;
        }

        $GLOBALS['VN_PDF_CLIENTE'] = ['marca' => marcaPdfDoUsuario()];
        $_GET = ['t' => vn_os_token((int)$alvoPdf['visita_id']), 'formato' => 'pdf'];
        require __DIR__ . '/os-pdf-publico.php';
        exit;
    }
} catch (Throwable $e) {
    $erroMsg = vn_public_error($e, 'painel-cliente');
}

/* =====================================================
   TELA
===================================================== */

$filtros = [
    'todas' => ['Todas', count($ordens)],
    'aberta' => ['Em aberto', count($abertas)],
    'em_andamento' => ['Em andamento', count($andamento)],
    'finalizada' => ['Finalizadas', count($finalizadas)],
    'cancelada' => ['Canceladas', count($canceladas)],
];

function pcDetalhes(array $o)
{
    $d = [];

    if ($o['realizado'] !== '') $d['Serviço realizado'] = $o['realizado'];
    if ($o['tipo'] !== '') $d['Tipo de serviço'] = $o['tipo'];
    if ($o['equipamento'] !== '') $d['Equipamento'] = $o['equipamento'];
    if ($o['garantia'] !== '') $d['Garantia'] = $o['garantia'];
    if ($o['tecnico'] !== '') $d['Técnico'] = $o['tecnico'];
    if ($o['obs_cliente'] !== '') $d['Observações'] = $o['obs_cliente'];

    return $d;
}

function renderOsCard(array $o)
{
    $det = pcDetalhes($o);
    $data = $o['status_local'] === 'finalizada' && $o['finalizado_em'] !== ''
        ? 'Finalizada em ' . $o['finalizado_em']
        : ($o['abertura'] !== '' ? 'Aberta em ' . $o['abertura'] : '');
    $busca = lowerSafe($o['codigo'] . ' ' . $o['pedido'] . ' ' . $o['endereco'] . ' ' . $o['realizado'] . ' ' . $o['status']);
    ?>
    <article class="pc-os pc-<?= h($o['status_local']) ?>" data-status="<?= h($o['status_local']) ?>" data-busca="<?= h($busca) ?>">
        <div class="pc-os-top">
            <div class="pc-os-id">
                <strong><?= h($o['codigo']) ?></strong>
                <?php if ($data !== ''): ?><span><?= h($data) ?></span><?php endif; ?>
            </div>
            <span class="pc-badge <?= h($o['statusCls']) ?>"><?= h($o['status']) ?></span>
        </div>

        <?php if ($o['pedido'] !== ''): ?>
            <p class="pc-os-desc"><?= h($o['pedido']) ?></p>
        <?php endif; ?>

        <?php if ($o['endereco'] !== ''): ?>
            <p class="pc-os-end"><span class="material-symbols-outlined" aria-hidden="true">location_on</span><?= h($o['endereco']) ?></p>
        <?php endif; ?>

        <?php if ($det): ?>
            <details class="pc-mais"<?= $o['status_local'] === 'finalizada' && $o['realizado'] !== '' ? ' open' : '' ?>>
                <summary>Ver detalhes</summary>
                <dl>
                    <?php foreach ($det as $rot => $val): ?>
                        <div><dt><?= h($rot) ?></dt><dd><?= nl2br(h($val)) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            </details>
        <?php endif; ?>

        <?php if ((int)$o['visita_id'] > 0 || ($o['status_local'] === 'aberta' && $o['id'] > 0)): ?>
            <div class="pc-os-acoes">
                <?php if ((int)$o['visita_id'] > 0): ?>
                    <a class="pc-btn pri" data-baixar data-nome="<?= h(preg_replace('/[^A-Za-z0-9_-]+/', '-', $o['codigo'])) ?>.pdf" href="painel-cliente.php?pdf=<?= (int)$o['id'] ?>"><span class="material-symbols-outlined" aria-hidden="true">picture_as_pdf</span>Baixar PDF</a>
                <?php endif; ?>
                <?php if ($o['status_local'] === 'aberta' && $o['id'] > 0): ?>
                    <form method="POST" data-danger data-confirm="Cancelar a solicitação <?= h($o['codigo']) ?>? Essa ação não pode ser desfeita." data-confirm-ok="Cancelar solicitação">
                        <input type="hidden" name="acao" value="cancelar_os">
                        <input type="hidden" name="id_os" value="<?= (int)$o['id'] ?>">
                        <button type="submit" class="pc-btn ghost">Cancelar solicitação</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </article>
    <?php
}

require_once __DIR__ . '/_vn_ui.php';
vn_ui_shell_start('Minhas Ordens de Serviço', 'painel-cliente', [
    'nav' => 'client',
    'css' => ['assets/css/vn-cliente.css'],
    'js' => ['assets/js/vn-download.js', 'assets/js/vn-cliente.js'],
]);
?>
<div class="pc" id="pcRoot">
    <header class="pc-hero">
        <div class="pc-hero-txt">
            <h1>Minhas ordens de serviço</h1>
            <p><?= h($nomeClientesTexto) ?></p>
        </div>
        <a class="pc-btn pri" href="os.php"><span class="material-symbols-outlined" aria-hidden="true">note_add</span>Solicitar serviço</a>
    </header>

    <?php if ($successMsg): ?>
        <div class="vn-alert ok" role="status"><?= h($successMsg) ?></div>
    <?php endif; ?>

    <?php if ($erroMsg): ?>
        <div class="vn-alert err" role="alert"><?= h($erroMsg) ?></div>
    <?php endif; ?>

    <?php if (!$erroMsg && !empty($ordens)): ?>
        <nav class="pc-filtros" aria-label="Filtrar por situação">
            <?php foreach ($filtros as $chave => [$rot, $qtd]): if ($chave !== 'todas' && $qtd === 0) continue; ?>
                <button type="button" data-filtro="<?= h($chave) ?>" aria-pressed="<?= $chave === 'todas' ? 'true' : 'false' ?>"><?= h($rot) ?> <b><?= (int)$qtd ?></b></button>
            <?php endforeach; ?>
        </nav>

        <label class="pc-busca">
            <span class="material-symbols-outlined" aria-hidden="true">search</span>
            <input type="search" id="pcBusca" placeholder="Buscar OS, endereço ou serviço" autocomplete="off" aria-label="Buscar OS">
        </label>

        <div class="pc-lista" id="pcLista">
            <?php foreach ($ordens as $o) renderOsCard($o); ?>
        </div>
        <p class="pc-vazio" id="pcVazio" hidden>Nenhuma OS encontrada com esse filtro.</p>
    <?php elseif (!$erroMsg): ?>
        <div class="pc-vazio-grande">
            <span class="material-symbols-outlined" aria-hidden="true">receipt_long</span>
            <h2>Nenhuma OS por aqui ainda</h2>
            <p>Quando você pedir um serviço, ele aparece nesta tela com o andamento e o PDF final.</p>
            <a class="pc-btn pri" href="os.php">Solicitar serviço</a>
        </div>
    <?php endif; ?>
</div>
<?php vn_ui_shell_end('painel-cliente'); ?>
