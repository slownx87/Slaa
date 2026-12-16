<?php
/*
    VN System - Notas Fiscais (NFS-e da VN System, emitidas pela Focus NFe)
    Abas:
      Notas              lista das notas emitidas, com situação, PDF/XML e cancelamento
      Emitir nota        formulário (cliente, serviço, valor, cobrança): TODOS os campos obrigatórios conferidos na tela e no servidor
      Outras cobranças   cobranças geradas por cada nota; ficam SEPARADAS de Cobranças/Mensalidades
      Configuração       ambiente (teste/produção), token da Focus, Inscrição Municipal, serviços e campos extras
    Regras e ligação com a Focus: _vn_nf_lib.php. Visual: assets/css/vn-notas.css. Comportamento: assets/js/vn-notas.js.
    Só admin abre (funcionário e cliente ficam barrados por vn_role_pages).
*/
require_once __DIR__ . '/_vn_orcamento_layout.php';
require_once __DIR__ . '/_vn_nf_lib.php';

const NF_ABAS = ['notas', 'nova', 'cobrancas', 'config'];
const NF_POR_PAGINA = 40;

function nf_aba(string $a): string { return in_array($a, NF_ABAS, true) ? $a : 'notas'; }

function nf_url(string $aba = 'notas', array $extra = []): string
{
    $p = $extra;
    if ($aba !== 'notas') { $p = ['aba' => $aba] + $p; }
    return 'notas-fiscais.php' . ($p ? '?' . http_build_query($p) : '');
}

function nf_json($v): string
{
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

$hoje = date('Y-m-d');
$mesAtual = date('Y-m');
$aba = nf_aba((string)($_GET['aba'] ?? 'notas'));
$usuario = (string)(vn_ui_user()['nome'] ?? 'admin');

// Se as tabelas não puderem ser criadas, para aqui com o motivo real (a porta de entrada mostra na tela),
// em vez de seguir e quebrar mais adiante numa consulta sem explicação.
try {
    nf_ensure_tables();
} catch (Throwable $e) {
    error_log('VN System [notas-fiscais tabelas] ' . $e->getMessage());
    throw new RuntimeException('Não consegui preparar as tabelas das notas fiscais no banco de dados: ' . $e->getMessage(), 0, $e);
}
$erroTela = '';

/* ------------------------------------------------------------------ baixar PDF/XML (GET) */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['baixar'])) {
    $n = nf_nota((int)($_GET['id'] ?? 0));
    if (!$n) {
        http_response_code(404);
        echo 'Nota não encontrada.';
        exit;
    }
    nf_baixar($n, (string)$_GET['baixar'] === 'xml' ? 'xml' : 'pdf');
}

/* ------------------------------------------------------------------ ações (POST) */
$formErros = [];
$formValores = null;

/* Responde e sai. $guardarAviso: o aviso aparece na próxima tela (use false quando a própria tela mostra o erro). */
function nf_responder(bool $ok, string $msg, string $destino, array $extra = [], bool $guardarAviso = true): void
{
    if ($guardarAviso) {
        $_SESSION['nf_flash'] = ['tipo' => $ok ? 'ok' : 'err', 'msg' => $msg];
    }
    if (vn_is_ajax()) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => $ok, 'msg' => $msg, 'redirect' => $destino] + $extra, JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . $destino);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');
    try {
        if ($acao === 'emitir') {
            $v = nf_validar($_POST);
            if ($v['erros']) {
                if (vn_is_ajax()) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['ok' => false, 'msg' => 'Faltam ou estão errados ' . count($v['erros']) . ' campo(s). Confira os avisos em vermelho.', 'erros' => $v['erros']], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                $formErros = $v['erros'];
                $formValores = $_POST;
                $aba = 'nova';
            } else {
                $r = nf_emitir($v['dados'], $usuario);
                // "Corrigir": a nota nova substitui a recusada que foi corrigida (some da lista), em vez de ficarem as duas.
                $corrige = (int)($_POST['corrige_id'] ?? 0);
                if ($r['id'] > 0 && $corrige > 0 && $corrige !== (int)$r['id'] && nf_excluir_erro($corrige)['ok']) {
                    $r['msg'] .= ' A nota recusada que você corrigiu foi substituída por esta.';
                }
                // Se a nota chegou a ser criada (mesmo recusada), volta para a lista: o formulário usado não vale mais.
                nf_responder($r['ok'], $r['msg'], $r['id'] > 0 ? nf_url('notas') : nf_url('nova'), ['id' => $r['id']], $r['id'] > 0 || !vn_is_ajax());
            }
        } elseif ($acao === 'nota_excluir') {
            $r = nf_excluir_erro((int)($_POST['nota_id'] ?? 0));
            nf_responder($r['ok'], $r['msg'], nf_url('notas', array_filter(['ver' => (string)($_POST['ver'] ?? '')])));
        } elseif ($acao === 'notas_excluir_erros') {
            $empFiltro = (int)($_POST['empresa'] ?? 0);
            $r = nf_excluir_erros($empFiltro > 0 ? $empFiltro : null);
            $msg = $r['excluidas'] > 0 ? ($r['excluidas'] === 1 ? '1 nota recusada excluída.' : $r['excluidas'] . ' notas recusadas excluídas.') : 'Não havia nota recusada para excluir.';
            if ($r['ficaram'] > 0) { $msg .= ' ' . $r['ficaram'] . ' ficou porque a cobrança já está paga.'; }
            nf_responder(true, $msg, nf_url('notas'));
        } elseif ($acao === 'sync') {
            $r = nf_sincronizar((int)($_POST['nota_id'] ?? 0));
            if (vn_is_ajax()) {
                header('Content-Type: application/json; charset=UTF-8');
                header('Cache-Control: no-store');
                echo json_encode($r, JSON_UNESCAPED_UNICODE);
                exit;
            }
            nf_responder($r['ok'], $r['msg'] !== '' ? $r['msg'] : 'Nota atualizada.', nf_url('notas'));
        } elseif ($acao === 'cancelar') {
            $r = nf_cancelar((int)($_POST['nota_id'] ?? 0), (string)($_POST['motivo'] ?? ''));
            nf_responder($r['ok'], $r['msg'], nf_url('notas'));
        } elseif ($acao === 'cob_pagar') {
            $id = (int)($_POST['cob_id'] ?? 0);
            $data = trim((string)($_POST['pago_em'] ?? ''));
            $forma = (string)($_POST['pago_forma'] ?? '');
            if (!nf_data_valida($data)) { throw new RuntimeException('Informe a data do pagamento.'); }
            if ($data > $hoje) { throw new RuntimeException('A data do pagamento não pode ser no futuro.'); }
            if (!isset(NF_FORMAS[$forma])) { throw new RuntimeException('Escolha como o cliente pagou.'); }
            $c = vn_fetch_one('SELECT status FROM vn_nf_cobrancas WHERE id = ?', [$id]);
            if (!$c || $c['status'] !== 'aberta') { throw new RuntimeException('Esta cobrança não está em aberto.'); }
            vn_exec("UPDATE vn_nf_cobrancas SET status = 'paga', pago_em = ?, pago_forma = ? WHERE id = ? AND status = 'aberta'", [$data, $forma, $id]);
            nf_responder(true, 'Pagamento registrado.', nf_url('cobrancas', ['ver' => (string)($_POST['ver'] ?? 'abertas')]));
        } elseif ($acao === 'cob_desfazer') {
            $id = (int)($_POST['cob_id'] ?? 0);
            vn_exec("UPDATE vn_nf_cobrancas SET status = 'aberta', pago_em = NULL, pago_forma = NULL WHERE id = ? AND status = 'paga'", [$id]);
            nf_responder(true, 'Pagamento desfeito: a cobrança voltou para "em aberto".', nf_url('cobrancas', ['ver' => 'abertas']));
        } elseif ($acao === 'cob_editar') {
            $id = (int)($_POST['cob_id'] ?? 0);
            $venc = trim((string)($_POST['vencimento'] ?? ''));
            $forma = (string)($_POST['forma'] ?? '');
            if (!nf_data_valida($venc)) { throw new RuntimeException('Informe o vencimento.'); }
            if (!isset(NF_FORMAS[$forma])) { throw new RuntimeException('Escolha a forma de pagamento.'); }
            $obs = nf_txt($_POST['observacao'] ?? '', 500);
            vn_exec("UPDATE vn_nf_cobrancas SET vencimento = ?, forma = ?, observacao = ? WHERE id = ? AND status = 'aberta'", [$venc, $forma, $obs !== '' ? $obs : null, $id]);
            nf_responder(true, 'Cobrança atualizada.', nf_url('cobrancas', ['ver' => (string)($_POST['ver'] ?? 'abertas')]));
        } elseif ($acao === 'cfg_salvar') {
            $amb = (string)($_POST['ambiente'] ?? '') === 'producao' ? 'producao' : 'homologacao';
            $tokens = [];
            foreach (['token_homologacao', 'token_producao'] as $k) {
                $novo = trim((string)($_POST[$k] ?? ''));
                if (!empty($_POST[$k . '_remover'])) {
                    $tokens[$k] = '';
                } elseif ($novo !== '') {
                    if (!preg_match('/^[A-Za-z0-9._-]{16,80}$/', $novo)) { throw new RuntimeException('O token da Focus parece errado (só letras e números, de 16 a 80 caracteres). Cole de novo, sem espaços.'); }
                    $tokens[$k] = $novo;
                }
            }
            $empAtual = nf_empresa_ativa();
            $temProd = array_key_exists('token_producao', $tokens) ? $tokens['token_producao'] !== '' : trim((string)($empAtual['token_producao'] ?? '')) !== '';
            if ($amb === 'producao' && !$temProd) { throw new RuntimeException('Para usar o ambiente de produção, informe antes o token de produção da Focus desta empresa.'); }
            $im = nf_digits($_POST['inscricao_municipal'] ?? '');
            if (strlen($im) > 20) { throw new RuntimeException('Inscrição Municipal grande demais.'); }
            $mun = nf_digits($_POST['municipio_ibge'] ?? '');
            if (strlen($mun) !== 7) { throw new RuntimeException('O código IBGE do município da empresa tem 7 números (Santo André = 3547809).'); }
            $op = (string)($_POST['opcao_simples'] ?? '3');
            $rg = (string)($_POST['regime_sn'] ?? '1');
            $re = (string)($_POST['regime_especial'] ?? '0');
            $extra = trim((string)($_POST['payload_extra'] ?? ''));
            if ($extra !== '') {
                $j = json_decode($extra, true);
                if (!is_array($j) || ($j && array_keys($j) === range(0, count($j) - 1))) { throw new RuntimeException('Os campos extras precisam ser um JSON no formato {"campo": "valor"}.'); }
                $extra = $j ? json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
            }
            // Ambiente e campos extras são do app (compartilhados por todas as empresas). Token, IM,
            // município e regime são de cada empresa (tabela vn_nf_empresas - cada empresa tem seu próprio
            // token na Focus).
            nf_cfg_set('payload_extra', $extra);
            nf_cfg_set('ambiente', $amb);
            $camposTok = '';
            $paramsTok = [];
            foreach ($tokens as $k => $t) { $camposTok .= ", $k = ?"; $paramsTok[] = $t !== '' ? $t : null; }
            vn_exec(
                "UPDATE vn_nf_empresas SET inscricao_municipal = ?, municipio_ibge = ?, opcao_simples = ?, regime_sn = ?, regime_especial = ?$camposTok WHERE id = ?",
                array_merge(
                    [
                        $im !== '' ? $im : null, $mun,
                        in_array($op, ['1', '2', '3'], true) ? $op : '3',
                        in_array($rg, ['1', '2', '3'], true) ? $rg : '1',
                        in_array($re, ['0', '1', '2', '3', '4', '5', '6', '9'], true) ? $re : '0',
                    ],
                    $paramsTok,
                    [$empAtual['id']]
                )
            );
            nf_responder(true, 'Configuração salva. Ambiente atual: ' . ($amb === 'producao' ? 'PRODUÇÃO (notas valem de verdade).' : 'teste (notas sem valor fiscal).'), nf_url('config'));
        } elseif ($acao === 'empresa_selecionar') {
            $okSel = nf_empresa_selecionar((int)($_POST['empresa_id'] ?? 0));
            nf_responder($okSel, $okSel ? 'Empresa selecionada.' : 'Empresa inválida.', nf_url('config'));
        } elseif ($acao === 'empresa_cadastrar') {
            $nome = nf_txt($_POST['nome'] ?? '', 180);
            if (mb_strlen($nome) < 3) { throw new RuntimeException('Informe a razão social da empresa.'); }
            $cnpj = nf_digits($_POST['cnpj'] ?? '');
            if (strlen($cnpj) !== 14) { throw new RuntimeException('O CNPJ tem 14 números.'); }
            if (vn_fetch_one('SELECT id FROM vn_nf_empresas WHERE cnpj = ?', [$cnpj])) { throw new RuntimeException('Já existe uma empresa com esse CNPJ cadastrada aqui.'); }
            $munNome = nf_txt($_POST['municipio_nome'] ?? '', 120);
            if (mb_strlen($munNome) < 2) { throw new RuntimeException('Informe o município da empresa.'); }
            $uf = strtoupper(trim((string)($_POST['uf'] ?? '')));
            if (!preg_match('/^[A-Z]{2}$/', $uf)) { throw new RuntimeException('A UF tem 2 letras (ex.: SP).'); }
            $munIbge = nf_digits($_POST['municipio_ibge'] ?? '');
            if (strlen($munIbge) !== 7) { throw new RuntimeException('O código IBGE do município tem 7 números.'); }
            $cep = nf_digits($_POST['cep'] ?? '');
            if ($cep !== '' && strlen($cep) !== 8) { throw new RuntimeException('O CEP tem 8 números.'); }
            $cpfResp = nf_digits($_POST['cpf_responsavel'] ?? '');
            if ($cpfResp !== '' && strlen($cpfResp) !== 11) { throw new RuntimeException('O CPF do responsável tem 11 números.'); }
            $regimeTrib = (string)($_POST['regime_tributario'] ?? '1');
            if (!in_array($regimeTrib, ['1', '2', '3', '4'], true)) { $regimeTrib = '1'; }
            $opSimples = (string)($_POST['opcao_simples'] ?? '3');
            if (!in_array($opSimples, ['1', '2', '3'], true)) { $opSimples = '3'; }
            $regSn = (string)($_POST['regime_sn'] ?? '1');
            if (!in_array($regSn, ['1', '2', '3'], true)) { $regSn = '1'; }
            $tokenMaster = trim((string)($_POST['token_master'] ?? ''));
            if ($tokenMaster === '') { $tokenMaster = trim(nf_cfg('token_master')); }
            if ($tokenMaster === '') { throw new RuntimeException('Informe o Token Master da conta Focus (painel da Focus → Minha Conta) para cadastrar uma empresa nova.'); }
            $certBase64 = '';
            $certSenha = '';
            $arqCert = $_FILES['certificado'] ?? null;
            if ($arqCert && (int)($arqCert['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ((int)$arqCert['error'] !== UPLOAD_ERR_OK) { throw new RuntimeException('Não consegui receber o arquivo do certificado. Tente enviar de novo.'); }
                $certSenha = (string)($_POST['senha_certificado'] ?? '');
                if ($certSenha === '') { throw new RuntimeException('Informe a senha do certificado enviado.'); }
                $conteudo = file_get_contents($arqCert['tmp_name']);
                if ($conteudo === false || $conteudo === '') { throw new RuntimeException('Não consegui ler o arquivo do certificado.'); }
                $certBase64 = base64_encode($conteudo);
            }
            $dadosEmpresa = [
                'nome' => $nome, 'cnpj' => $cnpj, 'municipio_nome' => $munNome, 'uf' => $uf,
                'inscricao_estadual' => nf_digits($_POST['inscricao_estadual'] ?? ''),
                'inscricao_municipal' => nf_digits($_POST['inscricao_municipal'] ?? ''),
                'cep' => $cep, 'logradouro' => nf_txt($_POST['logradouro'] ?? '', 190), 'numero' => nf_txt($_POST['numero'] ?? '', 20),
                'complemento' => nf_txt($_POST['complemento'] ?? '', 120), 'bairro' => nf_txt($_POST['bairro'] ?? '', 120),
                'telefone' => nf_digits($_POST['telefone'] ?? ''), 'email' => trim((string)($_POST['email'] ?? '')),
                'nome_responsavel' => nf_txt($_POST['nome_responsavel'] ?? '', 180), 'cpf_responsavel' => $cpfResp,
                'regime_tributario' => (int)$regimeTrib, 'certificado_base64' => $certBase64, 'certificado_senha' => $certSenha,
            ];
            $rf = nf_empresa_criar_focus($dadosEmpresa, $tokenMaster);
            if (!$rf['ok']) {
                nf_responder(false, $rf['msg'], nf_url('config'));
            }
            $focus = $rf['focus'];
            $agoraEmp = date('Y-m-d H:i:s');
            vn_exec(
                'INSERT INTO vn_nf_empresas (nome, cnpj, telefone, email, cep, logradouro, numero, complemento, bairro, municipio_nome, uf, municipio_ibge, inscricao_municipal, inscricao_estadual, nome_responsavel, cpf_responsavel, opcao_simples, regime_sn, regime_especial, token_producao, token_homologacao, focus_empresa_id, ativo, criado_em)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 1, ?)',
                [
                    $dadosEmpresa['nome'], $dadosEmpresa['cnpj'], $dadosEmpresa['telefone'] !== '' ? $dadosEmpresa['telefone'] : null,
                    $dadosEmpresa['email'] !== '' ? $dadosEmpresa['email'] : null, $dadosEmpresa['cep'] !== '' ? $dadosEmpresa['cep'] : null,
                    $dadosEmpresa['logradouro'] !== '' ? $dadosEmpresa['logradouro'] : null, $dadosEmpresa['numero'] !== '' ? $dadosEmpresa['numero'] : null,
                    $dadosEmpresa['complemento'] !== '' ? $dadosEmpresa['complemento'] : null, $dadosEmpresa['bairro'] !== '' ? $dadosEmpresa['bairro'] : null,
                    $dadosEmpresa['municipio_nome'], $dadosEmpresa['uf'], $dadosEmpresa['municipio_ibge'],
                    $dadosEmpresa['inscricao_municipal'] !== '' ? $dadosEmpresa['inscricao_municipal'] : null,
                    $dadosEmpresa['inscricao_estadual'] !== '' ? $dadosEmpresa['inscricao_estadual'] : null,
                    $dadosEmpresa['nome_responsavel'] !== '' ? $dadosEmpresa['nome_responsavel'] : null,
                    $dadosEmpresa['cpf_responsavel'] !== '' ? $dadosEmpresa['cpf_responsavel'] : null,
                    $opSimples, $regSn,
                    trim((string)($focus['token_producao'] ?? '')) !== '' ? trim((string)$focus['token_producao']) : null,
                    trim((string)($focus['token_homologacao'] ?? '')) !== '' ? trim((string)$focus['token_homologacao']) : null,
                    (int)($focus['id'] ?? 0) > 0 ? (int)$focus['id'] : null,
                    $agoraEmp,
                ]
            );
            $novoId = vn_last_id();
            if (trim((string)($_POST['token_master'] ?? '')) !== '') {
                nf_cfg_set('token_master', $tokenMaster);
            }
            nf_empresa_selecionar($novoId);
            $avisoCert = $certBase64 === '' ? ' Falta enviar o certificado digital (aqui ou direto no painel da Focus) antes de emitir notas de verdade.' : '';
            nf_responder(true, 'Empresa cadastrada na Focus e já selecionada.' . $avisoCert . ' Cadastre os serviços dela antes de emitir a primeira nota.', nf_url('config'));
        } elseif ($acao === 'serv_add') {
            $nome = nf_txt($_POST['nome'] ?? '', 120);
            $cod = nf_digits($_POST['codigo'] ?? '');
            $nbs = nf_digits($_POST['nbs'] ?? '');
            $codMun = nf_digits($_POST['cod_mun'] ?? '');
            $indOp = nf_digits($_POST['ind_op'] ?? '');
            if (mb_strlen($nome) < 3) { throw new RuntimeException('Dê um nome ao serviço (mínimo 3 letras).'); }
            if (strlen($cod) !== 6) { throw new RuntimeException('O código de tributação nacional tem 6 números (ex.: 01.07.01 → 010701). O contador informa.'); }
            if ($nbs !== '' && strlen($nbs) !== 9) { throw new RuntimeException('O código NBS tem 9 números (ex.: 1.2001.60.00 → 120016000). Deixe em branco se o contador não informou.'); }
            if ($codMun !== '' && strlen($codMun) !== 3) { throw new RuntimeException('O código de tributação municipal tem 3 números (ex.: 010). Deixe em branco se o contador não informou.'); }
            if ($indOp !== '' && strlen($indOp) !== 6) { throw new RuntimeException('O código indicador de operação tem 6 números (ex.: 050201). Deixe em branco se não souber.'); }
            vn_exec('INSERT INTO vn_nf_servicos (empresa_id, nome, codigo, nbs, cod_mun, ind_op, criado_em) VALUES (?, ?, ?, ?, ?, ?, ?)', [nf_empresa_ativa()['id'], $nome, $cod, $nbs !== '' ? $nbs : null, $codMun !== '' ? $codMun : null, $indOp !== '' ? $indOp : null, date('Y-m-d H:i:s')]);
            nf_responder(true, 'Serviço cadastrado.', nf_url('config'));
        } elseif ($acao === 'serv_conferir') {
            nf_cfg_set('servicos_conferidos', '1');
            nf_responder(true, 'Certo: códigos dos serviços marcados como confirmados.', nf_url('config'));
        } elseif ($acao === 'serv_del') {
            vn_exec('DELETE FROM vn_nf_servicos WHERE id = ?', [(int)($_POST['serv_id'] ?? 0)]);
            nf_responder(true, 'Serviço removido da lista (as notas já emitidas continuam como estão).', nf_url('config'));
        } elseif ($acao === 'focus_serie_consultar') {
            $r = nf_empresa_consultar_serie();
            $msg = $r['ok']
                ? ('Na Focus hoje: série ' . vn_h($r['serie_producao'] ?: '?') . ' em produção (próximo número ' . vn_h($r['proximo_producao'] ?: '?') . '); série ' . vn_h($r['serie_homologacao'] ?: '?') . ' em homologação.')
                : $r['msg'];
            nf_responder($r['ok'], $msg, nf_url('config'));
        } elseif ($acao === 'focus_serie_definir') {
            $r = nf_empresa_definir_serie((string)($_POST['serie_nova'] ?? ''));
            nf_responder($r['ok'], $r['msg'], nf_url('config'));
        } else {
            throw new RuntimeException('Ação inválida. Recarregue a página e tente de novo.');
        }
    } catch (Throwable $e) {
        $msg = $e instanceof RuntimeException ? $e->getMessage() : vn_public_error($e, 'notas-fiscais');
        $volta = nf_url(in_array($acao, ['cob_pagar', 'cob_desfazer', 'cob_editar'], true) ? 'cobrancas' : (in_array($acao, ['cfg_salvar', 'serv_add', 'serv_del', 'serv_conferir', 'focus_serie_consultar', 'focus_serie_definir', 'empresa_selecionar', 'empresa_cadastrar'], true) ? 'config' : ($acao === 'emitir' ? 'nova' : 'notas')));
        nf_responder(false, $msg, $volta);
    }
}

/* ------------------------------------------------------------------ leitura (GET) */
$flash = $_SESSION['nf_flash'] ?? null;
unset($_SESSION['nf_flash']);

$ambiente = nf_ambiente();
$empresas = nf_empresas();
$empresaAtiva = nf_empresa_ativa();
$pend = nf_pendencias_todas();
$servicos = nf_servicos();
$empresasPorId = [];
foreach ($empresas as $e) { $empresasPorId[(int)$e['id']] = $e['nome']; }
$multiEmpresa = count($empresas) > 1;
$ativa = $aba === 'cobrancas' ? 'notas-cobrancas' : 'notas-fiscais';

// Filtro opcional por empresa nas telas gerais (Notas/Cobranças mostram todas juntas por padrão).
$empFiltro = (int)($_GET['empresa'] ?? 0);
if ($empFiltro > 0 && !isset($empresasPorId[$empFiltro])) { $empFiltro = 0; }

// KPIs de notas (mês por faixa de datas, sem comparar texto de DATE_FORMAT: ver nf_faixa_mes)
[$mesIni, $mesFim] = nf_faixa_mes($mesAtual);
$wKpi = $empFiltro > 0 ? 'WHERE empresa_id = ?' : '';
$prKpi = [$mesIni, $mesFim, $mesIni, $mesFim];
if ($empFiltro > 0) { $prKpi[] = $empFiltro; }
$kN = vn_fetch_one(
    "SELECT
        COALESCE(SUM(CASE WHEN status = 'autorizada' AND criado_em >= ? AND criado_em < ? THEN valor END), 0) AS v_mes,
        COALESCE(SUM(CASE WHEN status = 'autorizada' AND criado_em >= ? AND criado_em < ? THEN 1 END), 0) AS q_mes,
        COALESCE(SUM(CASE WHEN status IN ('enviando','processando') THEN 1 END), 0) AS q_andamento,
        COALESCE(SUM(CASE WHEN status = 'erro' THEN 1 END), 0) AS q_erro,
        COALESCE(SUM(CASE WHEN status = 'autorizada' THEN 1 END), 0) AS q_ok,
        COUNT(*) AS q_todas
     FROM vn_nf_notas $wKpi",
    $prKpi
) ?: [];

$verNotas = (string)($_GET['ver'] ?? 'todas');
if (!in_array($verNotas, ['todas', 'autorizada', 'andamento', 'erro', 'cancelada'], true)) { $verNotas = 'todas'; }
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$pagina = max(1, (int)($_GET['p'] ?? 1));

$notas = [];
$totalNotas = 0;
if ($aba === 'notas') {
    $w = [];
    $pr = [];
    if ($empFiltro > 0) { $w[] = 'n.empresa_id = ?'; $pr[] = $empFiltro; }
    if ($verNotas === 'andamento') { $w[] = "n.status IN ('enviando','processando')"; }
    elseif ($verNotas !== 'todas') { $w[] = 'n.status = ?'; $pr[] = $verNotas; }
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $ou = ['n.tomador_nome LIKE ?', 'n.numero_nfse LIKE ?'];
        $pr[] = $like;
        $pr[] = $like;
        if (nf_digits($q) !== '') { $ou[] = 'n.tomador_doc LIKE ?'; $pr[] = '%' . nf_digits($q) . '%'; }
        $w[] = '(' . implode(' OR ', $ou) . ')';
    }
    $onde = $w ? ('WHERE ' . implode(' AND ', $w)) : '';
    $totalNotas = (int)(vn_fetch_one('SELECT COUNT(*) c FROM vn_nf_notas n ' . $onde, $pr)['c'] ?? 0);
    $notas = vn_fetch_all(
        'SELECT n.*, t.descricao, t.mensagem, t.link_pdf, t.link_xml, t.cancel_motivo, c.status AS cob_status, c.vencimento AS cob_venc FROM vn_nf_notas n LEFT JOIN vn_nf_textos t ON t.nota_id = n.id LEFT JOIN vn_nf_cobrancas c ON c.nota_id = n.id ' . $onde
        . ' ORDER BY n.id DESC LIMIT ' . NF_POR_PAGINA . ' OFFSET ' . (($pagina - 1) * NF_POR_PAGINA),
        $pr
    );
}

// Outras cobranças
$verCob = (string)($_GET['ver'] ?? 'abertas');
if (!in_array($verCob, ['abertas', 'atrasadas', 'pagas', 'canceladas', 'todas'], true)) { $verCob = 'abertas'; }
$resumoCob = [];
$cobrancas = [];
if ($aba === 'cobrancas') {
    $resumoCob = nf_cob_resumo($hoje, $mesAtual, $empFiltro > 0 ? $empFiltro : null);
    $w = [];
    $pr = [];
    if ($empFiltro > 0) { $w[] = 'n.empresa_id = ?'; $pr[] = $empFiltro; }
    if ($verCob === 'abertas') { $w[] = "c.status = 'aberta'"; }
    elseif ($verCob === 'atrasadas') { $w[] = "c.status = 'aberta' AND c.vencimento < ?"; $pr[] = $hoje; }
    elseif ($verCob === 'pagas') { $w[] = "c.status = 'paga'"; }
    elseif ($verCob === 'canceladas') { $w[] = "c.status = 'cancelada'"; }
    if ($q !== '') { $w[] = 'c.cliente_nome LIKE ?'; $pr[] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%'; }
    $onde = $w ? ('WHERE ' . implode(' AND ', $w)) : '';
    $cobrancas = vn_fetch_all(
        'SELECT c.*, n.numero_nfse, n.status AS nota_status, n.ref AS nota_ref, n.servico_nome, n.empresa_id FROM vn_nf_cobrancas c JOIN vn_nf_notas n ON n.id = c.nota_id ' . $onde
        . ' ORDER BY (c.status = \'aberta\') DESC, c.vencimento ASC, c.id DESC LIMIT 200',
        $pr
    );
}

// Formulário de nova nota
$clientes = [];
$copiar = null;
$corrigeId = 0;   // nota recusada que o formulário vai substituir (botão Corrigir)
$servicosPorEmpresa = [];
if ($aba === 'nova') {
    $clientes = nf_clientes();
    foreach ($empresas as $e) {
        $servicosPorEmpresa[(int)$e['id']] = nf_servicos((int)$e['id']);
    }
    if ($formValores === null && !empty($_GET['copiar'])) {
        $copiar = nf_nota((int)$_GET['copiar']);
        if ($copiar && $copiar['status'] === 'erro') { $corrigeId = (int)$copiar['id']; } else { $copiar = null; }
    }
}

$ambienteTxt = $ambiente === 'producao' ? 'Produção' : 'Teste';

vn_ui_shell_start('Notas Fiscais', $ativa, [
    'css' => ['assets/css/vn-cobrancas.css', 'assets/css/vn-notas.css'],
    'js'  => ['assets/js/vn-download.js', 'assets/js/vn-notas.js'],
    'sub' => 'NFS-e da VN System · ' . $ambienteTxt,
]);
?>
<div id="nfRoot" class="nf cb" data-aba="<?php echo vn_h($aba); ?>" data-hoje="<?php echo vn_h($hoje); ?>" data-ambiente="<?php echo vn_h($ambiente); ?>">

<?php if ($flash && !empty($flash['msg'])): $ft = ($flash['tipo'] ?? '') === 'err' ? 'err' : 'ok'; ?>
    <div class="vn-alert <?php echo $ft; ?>" role="status"><?php echo vn_h($flash['msg']); ?></div>
<?php endif; ?>
<?php if ($erroTela): ?>
    <div class="vn-alert err" role="alert"><?php echo vn_h($erroTela); ?></div>
<?php endif; ?>

<div class="cb-head">
    <div class="cb-head-text"><strong>Notas fiscais</strong><span>Emita a nota de serviço da VN System e acompanhe as cobranças que cada nota gera.</span></div>
    <div class="cb-head-acts">
        <span class="nf-amb nf-amb-<?php echo $ambiente; ?>" title="<?php echo $ambiente === 'producao' ? 'As notas emitidas valem de verdade.' : 'Notas de teste: não têm valor fiscal.'; ?>"><span class="material-symbols-outlined" aria-hidden="true"><?php echo $ambiente === 'producao' ? 'verified_user' : 'info'; ?></span><?php echo $ambiente === 'producao' ? 'Produção' : 'Ambiente de teste'; ?></span>
        <?php if ($aba !== 'nova'): ?><a class="cb-btn pri cb-primary" href="<?php echo vn_h(nf_url('nova')); ?>"><span class="material-symbols-outlined" aria-hidden="true">add</span>Emitir nota</a><?php endif; ?>
    </div>
</div>

<nav class="cb-seg nf-abas" aria-label="Seções das notas fiscais">
    <a href="<?php echo vn_h(nf_url('notas')); ?>"<?php echo $aba === 'notas' ? ' aria-pressed="true" aria-current="page"' : ' aria-pressed="false"'; ?>><span class="material-symbols-outlined" aria-hidden="true">description</span>Notas</a>
    <a href="<?php echo vn_h(nf_url('nova')); ?>"<?php echo $aba === 'nova' ? ' aria-pressed="true" aria-current="page"' : ' aria-pressed="false"'; ?>><span class="material-symbols-outlined" aria-hidden="true">note_add</span>Emitir nota</a>
    <a href="<?php echo vn_h(nf_url('cobrancas')); ?>"<?php echo $aba === 'cobrancas' ? ' aria-pressed="true" aria-current="page"' : ' aria-pressed="false"'; ?>><span class="material-symbols-outlined" aria-hidden="true">price_check</span>Outras cobranças</a>
    <a href="<?php echo vn_h(nf_url('config')); ?>"<?php echo $aba === 'config' ? ' aria-pressed="true" aria-current="page"' : ' aria-pressed="false"'; ?>><span class="material-symbols-outlined" aria-hidden="true">tune</span>Configuração</a>
</nav>

<?php if ($ambiente === 'homologacao' && $aba !== 'config'): ?>
    <div class="vn-alert info nf-banner" role="note"><span class="material-symbols-outlined" aria-hidden="true">info</span><span><strong>Ambiente de teste.</strong> As notas emitidas agora são só para testar: não têm valor fiscal e não vão para a prefeitura de verdade. Para emitir de verdade, troque para produção em Configuração.</span></div>
<?php endif; ?>

<?php if ($pend && $aba !== 'config'): ?>
    <div class="nf-pend" role="alert">
        <span class="material-symbols-outlined" aria-hidden="true">warning</span>
        <div>
            <strong>Antes de emitir, falta configurar:</strong>
            <ul><?php foreach ($pend as $x): ?><li><?php echo vn_h($x); ?></li><?php endforeach; ?></ul>
        </div>
        <a class="cb-btn pri" href="<?php echo vn_h(nf_url('config')); ?>">Abrir Configuração</a>
    </div>
<?php endif; ?>

<?php
/* ============================================================== ABA: NOTAS */
if ($aba === 'notas'):
    $segN = ['todas' => ['Todas', (int)($kN['q_todas'] ?? 0)], 'autorizada' => ['Autorizadas', (int)($kN['q_ok'] ?? 0)], 'andamento' => ['Em andamento', (int)($kN['q_andamento'] ?? 0)], 'erro' => ['Recusadas', (int)($kN['q_erro'] ?? 0)], 'cancelada' => ['Canceladas', null]];
?>
<div class="cb-kpis">
    <div class="cb-kpi is-ok"><span class="l"><span class="material-symbols-outlined" aria-hidden="true">description</span>Emitido no mês</span><span class="v"><?php echo vn_h(vn_money($kN['v_mes'] ?? 0)); ?></span><span class="s"><?php echo (int)($kN['q_mes'] ?? 0); ?> nota(s) autorizada(s) em <?php echo vn_h(date('m/Y')); ?></span></div>
    <a class="cb-kpi" href="<?php echo vn_h(nf_url('notas', ['ver' => 'autorizada'])); ?>"><span class="l"><span class="material-symbols-outlined" aria-hidden="true">check_circle</span>Autorizadas</span><span class="v"><?php echo (int)($kN['q_ok'] ?? 0); ?></span><span class="s">no total</span></a>
    <a class="cb-kpi is-warn" href="<?php echo vn_h(nf_url('notas', ['ver' => 'andamento'])); ?>"><span class="l"><span class="material-symbols-outlined" aria-hidden="true">hourglass_top</span>Em andamento</span><span class="v"><?php echo (int)($kN['q_andamento'] ?? 0); ?></span><span class="s">esperando a prefeitura</span></a>
    <a class="cb-kpi<?php echo (int)($kN['q_erro'] ?? 0) > 0 ? ' is-danger' : ''; ?>" href="<?php echo vn_h(nf_url('notas', ['ver' => 'erro'])); ?>"><span class="l"><span class="material-symbols-outlined" aria-hidden="true">error</span>Recusadas</span><span class="v"><?php echo (int)($kN['q_erro'] ?? 0); ?></span><span class="s">precisam de correção</span></a>
</div>

<div class="nf-barra">
    <nav class="cb-seg" aria-label="Filtrar notas">
        <?php foreach ($segN as $k => [$rot, $qtd]): ?>
            <a href="<?php echo vn_h(nf_url('notas', array_filter(['ver' => $k === 'todas' ? '' : $k, 'q' => $q, 'empresa' => $empFiltro > 0 ? $empFiltro : '']))); ?>"<?php echo $k === $verNotas ? ' aria-pressed="true"' : ' aria-pressed="false"'; ?>><?php echo vn_h($rot); ?><?php if ($qtd !== null): ?> <span class="n"><?php echo $qtd; ?></span><?php endif; ?></a>
        <?php endforeach; ?>
    </nav>
    <form class="nf-busca" method="get" action="notas-fiscais.php" role="search">
        <?php if ($verNotas !== 'todas'): ?><input type="hidden" name="ver" value="<?php echo vn_h($verNotas); ?>"><?php endif; ?>
        <span class="material-symbols-outlined" aria-hidden="true">search</span>
        <input type="search" name="q" value="<?php echo vn_h($q); ?>" placeholder="Buscar cliente, CPF/CNPJ ou nº" aria-label="Buscar nota" autocomplete="off">
    </form>
    <?php if ($multiEmpresa): ?>
    <form class="nf-filtro-emp" method="get" action="notas-fiscais.php">
        <?php if ($verNotas !== 'todas'): ?><input type="hidden" name="ver" value="<?php echo vn_h($verNotas); ?>"><?php endif; ?>
        <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?php echo vn_h($q); ?>"><?php endif; ?>
        <select name="empresa" aria-label="Filtrar por empresa" onchange="if(this.form.requestSubmit){this.form.requestSubmit();}else{this.form.submit();}">
            <option value="0">Todas as empresas</option>
            <?php foreach ($empresas as $e): ?><option value="<?php echo (int)$e['id']; ?>"<?php echo $empFiltro === (int)$e['id'] ? ' selected' : ''; ?>><?php echo vn_h($e['nome']); ?></option><?php endforeach; ?>
        </select>
    </form>
    <?php endif; ?>
</div>

<?php if ($verNotas === 'erro' && $notas): ?>
<form method="post" action="notas-fiscais.php" class="nf-limpar" data-danger data-confirm="Excluir TODAS as notas recusadas da lista? Notas emitidas ou canceladas não são afetadas."><input type="hidden" name="acao" value="notas_excluir_erros"><?php if ($empFiltro > 0): ?><input type="hidden" name="empresa" value="<?php echo (int)$empFiltro; ?>"><?php endif; ?><button type="submit" class="cb-btn sm bad"><span class="material-symbols-outlined" aria-hidden="true">delete</span>Excluir todas as recusadas</button></form>
<?php endif; ?>

<?php if (!$notas): ?>
    <div class="cb-empty">
        <span class="material-symbols-outlined" aria-hidden="true">description</span>
        <strong><?php echo $q !== '' || $verNotas !== 'todas' ? 'Nenhuma nota neste filtro' : 'Nenhuma nota emitida ainda'; ?></strong>
        <span><?php echo $q !== '' || $verNotas !== 'todas' ? 'Tente outro filtro ou limpe a busca.' : 'Toque em "Emitir nota" para fazer a primeira.'; ?></span>
        <div class="cb-empty-acts"><a class="cb-btn pri" href="<?php echo vn_h(nf_url('nova')); ?>"><span class="material-symbols-outlined" aria-hidden="true">add</span>Emitir nota</a></div>
    </div>
<?php else: ?>
    <div class="cb-list nf-lista">
    <?php foreach ($notas as $n):
        [$stRot, $stCls] = nf_status_rotulo((string)$n['status']);
        $aberta = in_array($n['status'], ['enviando', 'processando'], true);
    ?>
        <article class="cb-row nf-nota is-<?php echo vn_h($n['status']); ?>" data-nota="<?php echo (int)$n['id']; ?>" data-status="<?php echo vn_h($n['status']); ?>">
            <div class="cb-ico"><span class="material-symbols-outlined" aria-hidden="true"><?php echo $n['status'] === 'erro' ? 'error' : ($n['status'] === 'cancelada' ? 'close' : ($aberta ? 'hourglass_top' : 'description')); ?></span></div>
            <div class="cb-main">
                <button type="button" class="cb-name" data-nf-abrir="nfDet<?php echo (int)$n['id']; ?>"><?php echo vn_h($n['tomador_nome']); ?></button>
                <span class="nf-st nf-st-<?php echo $stCls; ?>" data-nf-st><?php echo vn_h($stRot); ?></span>
                <?php if ($n['ambiente'] === 'homologacao'): ?><span class="nf-teste" title="Nota de teste, sem valor fiscal">TESTE</span><?php endif; ?>
                <div class="cb-sub"><?php echo $multiEmpresa ? vn_h($empresasPorId[(int)$n['empresa_id']] ?? '?') . ' · ' : ''; ?><?php echo $n['numero_nfse'] ? 'NFS-e nº ' . vn_h($n['numero_nfse']) . ' · ' : ''; ?><?php echo vn_h($n['servico_nome']); ?> · <?php echo vn_h(vn_date_br($n['criado_em'])); ?></div>
                <?php if ($n['status'] === 'erro' && (string)$n['mensagem'] !== ''): ?><div class="nf-msg err"><?php echo vn_h(mb_substr((string)$n['mensagem'], 0, 220)); ?></div><?php endif; ?>
                <?php if ($aberta): ?><div class="nf-msg info" data-nf-msg>A prefeitura está processando a nota. Esta tela atualiza sozinha.</div><?php endif; ?>
            </div>
            <div class="cb-when"><span class="cb-valor"><?php echo vn_h(vn_money($n['valor'])); ?></span><span class="cb-venc"><?php echo $n['cob_status'] === 'paga' ? 'Cobrança paga' : ($n['cob_status'] === 'aberta' ? 'Cobrança vence ' . vn_h(substr(vn_date_br($n['cob_venc']), 0, 5)) : ''); ?></span></div>
            <div class="cb-acts">
                <?php if ($aberta): ?><button type="button" class="cb-btn sm" data-nf-sync="<?php echo (int)$n['id']; ?>"><span class="material-symbols-outlined" aria-hidden="true">refresh</span>Atualizar</button><?php endif; ?>
                <?php if ($n['status'] === 'autorizada' && $n['link_pdf']): ?><a class="cb-btn sm" href="<?php echo vn_h(nf_url('notas', ['baixar' => 'pdf', 'id' => $n['id']])); ?>" data-baixar data-nome="nfse-<?php echo vn_h($n['numero_nfse'] ?: $n['id']); ?>.pdf"><span class="material-symbols-outlined" aria-hidden="true">picture_as_pdf</span>PDF</a><?php endif; ?>
                <?php if ($n['status'] === 'erro'): ?><a class="cb-btn sm pri" href="<?php echo vn_h(nf_url('nova', ['copiar' => $n['id']])); ?>"><span class="material-symbols-outlined" aria-hidden="true">edit</span>Corrigir</a>
                <form method="post" action="notas-fiscais.php" data-danger data-confirm="Excluir a nota recusada de &quot;<?php echo vn_h($n['tomador_nome']); ?>&quot;? Ela some da lista."><input type="hidden" name="acao" value="nota_excluir"><input type="hidden" name="nota_id" value="<?php echo (int)$n['id']; ?>"><input type="hidden" name="ver" value="<?php echo vn_h($verNotas === 'todas' ? '' : $verNotas); ?>"><button type="submit" class="cb-btn sm bad icon" aria-label="Excluir nota recusada de <?php echo vn_h($n['tomador_nome']); ?>"><span class="material-symbols-outlined" aria-hidden="true">delete</span></button></form><?php endif; ?>
                <button type="button" class="cb-btn sm icon" data-nf-abrir="nfDet<?php echo (int)$n['id']; ?>" aria-label="Ver detalhes da nota de <?php echo vn_h($n['tomador_nome']); ?>"><span class="material-symbols-outlined" aria-hidden="true">chevron_right</span></button>
            </div>
        </article>
    <?php endforeach; ?>
    </div>
    <?php if ($totalNotas > $pagina * NF_POR_PAGINA || $pagina > 1): ?>
        <div class="nf-pag">
            <?php if ($pagina > 1): ?><a class="cb-btn" href="<?php echo vn_h(nf_url('notas', array_filter(['ver' => $verNotas === 'todas' ? '' : $verNotas, 'q' => $q, 'empresa' => $empFiltro > 0 ? $empFiltro : '', 'p' => $pagina - 1 > 1 ? $pagina - 1 : '']))); ?>">Anteriores</a><?php endif; ?>
            <span>Página <?php echo $pagina; ?> de <?php echo max(1, (int)ceil($totalNotas / NF_POR_PAGINA)); ?></span>
            <?php if ($totalNotas > $pagina * NF_POR_PAGINA): ?><a class="cb-btn" href="<?php echo vn_h(nf_url('notas', array_filter(['ver' => $verNotas === 'todas' ? '' : $verNotas, 'q' => $q, 'empresa' => $empFiltro > 0 ? $empFiltro : '', 'p' => $pagina + 1]))); ?>">Próximas</a><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php foreach ($notas as $n):
        [$stRot, $stCls] = nf_status_rotulo((string)$n['status']);
        $linhas = [];
        if ($multiEmpresa) { $linhas[] = ['Empresa', $empresasPorId[(int)$n['empresa_id']] ?? '?']; }
        $linhas = array_merge($linhas, [
            ['Cliente', $n['tomador_nome']],
            [strlen($n['tomador_doc']) === 14 ? 'CNPJ' : 'CPF', $n['tomador_doc']],
            ['Inscrição municipal', $n['tomador_im'] !== null && $n['tomador_im'] !== '' ? $n['tomador_im'] : '-'],
            ['E-mail', $n['tomador_email']],
            ['Telefone', $n['tomador_telefone']],
            ['Endereço', trim($n['tomador_logradouro'] . ', ' . $n['tomador_numero'] . ($n['tomador_complemento'] ? ' - ' . $n['tomador_complemento'] : '') . ' · ' . $n['tomador_bairro'] . ' · ' . $n['tomador_cidade'] . '/' . $n['tomador_uf'] . ' · CEP ' . $n['tomador_cep'])],
            ['Serviço', $n['servico_nome'] . ' (código ' . $n['servico_codigo'] . ')'],
            ['Descrição', $n['descricao']],
            ['Valor', vn_money($n['valor'])],
            ['Data do serviço', vn_date_br($n['competencia'])],
            ['ISS retido', (int)$n['iss_retido'] === 1 ? 'Sim' : 'Não'],
            ['Código de verificação', $n['codigo_verificacao']],
            ['Emitida em', vn_date_br($n['criado_em']) . ' por ' . $n['criado_por']],
            ['Ambiente', $n['ambiente'] === 'producao' ? 'Produção' : 'Teste (sem valor fiscal)'],
        ]);
        if ($n['status'] === 'cancelada') { $linhas[] = ['Cancelada em', vn_date_br($n['cancelada_em'])]; $linhas[] = ['Motivo do cancelamento', $n['cancel_motivo']]; }
    ?>
    <dialog class="cb-sheet largo" id="nfDet<?php echo (int)$n['id']; ?>" aria-labelledby="nfDetT<?php echo (int)$n['id']; ?>"><div class="cb-sheet-in">
        <div class="cb-sheet-head"><h3 id="nfDetT<?php echo (int)$n['id']; ?>">Nota de <?php echo vn_h($n['tomador_nome']); ?><small><span class="nf-st nf-st-<?php echo $stCls; ?>"><?php echo vn_h($stRot); ?></span> <?php echo $n['numero_nfse'] ? ' · NFS-e nº ' . vn_h($n['numero_nfse']) : ''; ?></small></h3>
            <button type="button" class="cb-x" data-nf-fechar aria-label="Fechar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></div>
        <div class="cb-sheet-body">
            <?php if ($n['status'] === 'erro'): ?><div class="vn-alert err" role="alert"><span><strong>A nota foi recusada.</strong> <?php echo vn_h((string)$n['mensagem']); ?></span></div><?php endif; ?>
            <?php if ($n['status'] === 'enviando' && (string)$n['mensagem'] !== ''): ?><div class="vn-alert warn"><?php echo vn_h((string)$n['mensagem']); ?></div><?php endif; ?>
            <dl class="nf-dl">
                <?php foreach ($linhas as [$k, $v]): if (trim((string)$v) === '') { continue; } ?>
                    <div><dt><?php echo vn_h($k); ?></dt><dd><?php echo nl2br(vn_h((string)$v)); ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php if ($n['status'] === 'autorizada' && preg_match('#^https://#i', (string)$n['link_pdf'])): ?>
                <p class="nf-link-orig"><a href="<?php echo vn_h($n['link_pdf']); ?>" target="_blank" rel="noopener noreferrer">Abrir o link original da nota</a> (se o botão PDF não baixar)</p>
            <?php endif; ?>
        </div>
        <div class="cb-sheet-foot">
            <?php if ($n['status'] === 'autorizada'): ?>
                <?php if ($n['link_pdf']): ?><a class="cb-btn" href="<?php echo vn_h(nf_url('notas', ['baixar' => 'pdf', 'id' => $n['id']])); ?>" data-baixar data-nome="nfse-<?php echo vn_h($n['numero_nfse'] ?: $n['id']); ?>.pdf"><span class="material-symbols-outlined" aria-hidden="true">picture_as_pdf</span>PDF</a><?php endif; ?>
                <?php if ($n['link_xml']): ?><a class="cb-btn" href="<?php echo vn_h(nf_url('notas', ['baixar' => 'xml', 'id' => $n['id']])); ?>" data-baixar data-nome="nfse-<?php echo vn_h($n['numero_nfse'] ?: $n['id']); ?>.xml"><span class="material-symbols-outlined" aria-hidden="true">download</span>XML</a><?php endif; ?>
                <?php $wa = vn_wa_link($n['tomador_telefone'], 'Olá! Segue a nota fiscal' . ($n['numero_nfse'] ? ' nº ' . $n['numero_nfse'] : '') . ' no valor de ' . vn_money($n['valor']) . '. VN System.'); ?>
                <a class="cb-btn" href="<?php echo vn_h($wa); ?>" target="_blank" rel="noopener"><span class="material-symbols-outlined" aria-hidden="true">chat</span>WhatsApp</a>
                <button type="button" class="cb-btn bad push" data-nf-cancelar="<?php echo (int)$n['id']; ?>" data-nome="<?php echo vn_h($n['tomador_nome']); ?>"><span class="material-symbols-outlined" aria-hidden="true">close</span>Cancelar nota</button>
            <?php elseif ($n['status'] === 'erro'): ?>
                <a class="cb-btn pri" href="<?php echo vn_h(nf_url('nova', ['copiar' => $n['id']])); ?>"><span class="material-symbols-outlined" aria-hidden="true">edit</span>Corrigir e emitir de novo</a>
                <form method="post" action="notas-fiscais.php" class="push" data-danger data-confirm="Excluir a nota recusada de &quot;<?php echo vn_h($n['tomador_nome']); ?>&quot;? Ela some da lista."><input type="hidden" name="acao" value="nota_excluir"><input type="hidden" name="nota_id" value="<?php echo (int)$n['id']; ?>"><button type="submit" class="cb-btn bad"><span class="material-symbols-outlined" aria-hidden="true">delete</span>Excluir nota</button></form>
            <?php elseif (in_array($n['status'], ['enviando', 'processando'], true)): ?>
                <button type="button" class="cb-btn pri" data-nf-sync="<?php echo (int)$n['id']; ?>"><span class="material-symbols-outlined" aria-hidden="true">refresh</span>Atualizar situação</button>
            <?php endif; ?>
            <button type="button" class="cb-btn" data-nf-fechar>Fechar</button>
        </div>
    </div></dialog>
    <?php endforeach; ?>

    <dialog class="cb-sheet" id="nfDlgCancelar" aria-labelledby="nfCancTit"><div class="cb-sheet-in">
        <form method="post" class="cb-sheet-form" data-nf-form-cancelar>
            <input type="hidden" name="acao" value="cancelar"><input type="hidden" name="nota_id" value="0">
            <div class="cb-sheet-head"><h3 id="nfCancTit">Cancelar nota fiscal<small data-nf-canc-nome></small></h3><button type="button" class="cb-x" data-nf-fechar aria-label="Fechar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></div>
            <div class="cb-sheet-body">
                <div class="vn-alert warn"><span>O cancelamento vai à prefeitura e <strong>não dá para desfazer</strong>. A cobrança desta nota também será cancelada.</span></div>
                <div class="cb-f"><label for="nfMotivo">Motivo do cancelamento * <small>(mínimo 15 letras)</small></label><textarea id="nfMotivo" name="motivo" required minlength="15" maxlength="255" rows="3" placeholder="Ex.: valor digitado errado, serviço não foi realizado..."></textarea></div>
            </div>
            <div class="cb-sheet-foot"><button type="button" class="cb-btn" data-nf-fechar>Voltar</button><button type="submit" class="cb-btn bad push"><span class="material-symbols-outlined" aria-hidden="true">close</span>Cancelar a nota</button></div>
        </form>
    </div></dialog>
<?php endif; ?>
<?php endif; /* fim aba notas */ ?>

<?php
/* ============================================================== ABA: EMITIR NOTA */
if ($aba === 'nova'):
    $v = $formValores ?? [];
    if ($copiar) {
        $v = [
            'cliente_id' => $copiar['cliente_id'], 'tomador_nome' => $copiar['tomador_nome'], 'tomador_doc' => $copiar['tomador_doc'], 'tomador_im' => $copiar['tomador_im'], 'tomador_email' => $copiar['tomador_email'],
            'tomador_telefone' => $copiar['tomador_telefone'], 'tomador_cep' => $copiar['tomador_cep'], 'tomador_logradouro' => $copiar['tomador_logradouro'],
            'tomador_numero' => $copiar['tomador_numero'], 'tomador_complemento' => $copiar['tomador_complemento'], 'tomador_bairro' => $copiar['tomador_bairro'],
            'tomador_cidade' => $copiar['tomador_cidade'], 'tomador_uf' => $copiar['tomador_uf'], 'tomador_ibge' => $copiar['tomador_ibge'],
            'servico_id' => $copiar['servico_id'], 'descricao' => $copiar['descricao'], 'valor' => number_format((float)$copiar['valor'], 2, ',', '.'),
            'local_ibge' => $copiar['local_ibge'], 'iss_retido' => (string)(int)$copiar['iss_retido'],
            'empresa_id' => $copiar['empresa_id'],
        ];
    }
    $val = static function (string $k, string $pad = '') use ($v): string { return vn_h((string)($v[$k] ?? $pad)); };
    $err = static function (string $k) use ($formErros): string { return isset($formErros[$k]) ? '<small class="nf-erro" role="alert">' . vn_h($formErros[$k]) . '</small>' : '<small class="nf-erro" role="alert" hidden></small>'; };
    $cl = static function (string $k) use ($formErros): string { return isset($formErros[$k]) ? ' is-erro' : ''; };
    $formRef = bin2hex(random_bytes(12));

    // Empresa escolhida NO FORMULÁRIO (reaproveita o que foi submetido/copiado; senão sugere a empresa
    // ativa da sessão, mas o campo abaixo pode trocar - é essa escolha que vale pra nota, não a da sessão).
    $empresaNovaId = (int)($v['empresa_id'] ?? $empresaAtiva['id']);
    if (!isset($empresasPorId[$empresaNovaId])) { $empresaNovaId = (int)$empresaAtiva['id']; }
    $empresaNova = nf_empresa_por_id($empresaNovaId) ?? $empresaAtiva;
    $servicosNova = $servicosPorEmpresa[$empresaNovaId] ?? [];

    $localIbge = (string)($v['local_ibge'] ?? $empresaNova['municipio_ibge']);
    $competencia = (string)($v['competencia'] ?? $hoje);
    $venc = (string)($v['cob_vencimento'] ?? date('Y-m-d', strtotime('+7 days')));
    $forma = (string)($v['cob_forma'] ?? 'pix');

    // Só o que o navegador precisa pra trocar serviço/sede sem recarregar a página ao mudar a empresa -
    // nunca os tokens da Focus (ficam só no servidor).
    $empresasJson = array_map(static function (array $e): array {
        return ['id' => (int)$e['id'], 'nome' => $e['nome'], 'municipio_ibge' => $e['municipio_ibge'], 'municipio_nome' => $e['municipio_nome'], 'uf' => $e['uf']];
    }, $empresas);
    $servicosPorEmpresaJson = array_map(static function (array $lista): array {
        return array_map(static function (array $s): array { return ['id' => (int)$s['id'], 'nome' => $s['nome'], 'codigo' => $s['codigo']]; }, $lista);
    }, $servicosPorEmpresa);
    $sedeNomeFmt = trim((string)($empresaNova['municipio_nome'] ?? ''));
    $sedeLabel = $sedeNomeFmt !== '' ? ('Em ' . $sedeNomeFmt . (!empty($empresaNova['uf']) ? '/' . $empresaNova['uf'] : '') . ' (nossa sede)') : 'Na sede da empresa';
?>
<?php if ($copiar): ?><div class="vn-alert info" role="note"><span>Dados copiados da nota recusada de <strong><?php echo vn_h($copiar['tomador_nome']); ?></strong>. Corrija o que for preciso e emita de novo: a nova nota <strong>substitui</strong> a recusada.<?php if ((string)$copiar['mensagem'] !== ''): ?> Motivo da recusa: <?php echo vn_h(mb_substr((string)$copiar['mensagem'], 0, 300)); ?><?php endif; ?></span></div><?php endif; ?>
<?php if ($formErros): ?><div class="vn-alert err" role="alert">Faltam ou estão errados <?php echo count($formErros); ?> campo(s). Confira os avisos em vermelho.</div><?php endif; ?>

<script type="application/json" id="nfDados"><?php echo nf_json(['clientes' => $clientes, 'sede_ibge' => $empresaNova['municipio_ibge'], 'hoje' => $hoje, 'empresas' => $empresasJson, 'servicos_por_empresa' => $servicosPorEmpresaJson]); ?></script>

<form method="post" action="notas-fiscais.php?aba=nova" id="nfForm" class="nf-form" novalidate autocomplete="off">
    <input type="hidden" name="acao" value="emitir">
    <input type="hidden" name="form_ref" value="<?php echo vn_h($formRef); ?>">
    <?php if ($formValores !== null) { $corrigeId = (int)($formValores['corrige_id'] ?? 0); } ?>
    <input type="hidden" name="corrige_id" value="<?php echo (int)$corrigeId; ?>">

    <div class="nf-main">
        <section class="nf-card" aria-labelledby="nfS1">
            <header class="nf-card-h"><span class="nf-num">1</span><div><h2 id="nfS1">Cliente</h2><p>Quem está recebendo o serviço. Escolha um cliente cadastrado ou digite os dados.</p></div></header>
            <div class="cb-form">
                <div class="cb-f full<?php echo $cl('cliente_id'); ?>">
                    <label for="nfCliente">Cliente cadastrado <small>(opcional: preenche os dados abaixo)</small></label>
                    <select id="nfCliente" name="cliente_id" data-buscar>
                        <option value="">Cliente novo (digitar os dados abaixo)</option>
                        <?php foreach ($clientes as $c): ?><option value="<?php echo (int)$c['id']; ?>" data-tel="<?php echo vn_h($c['tel']); ?>" data-email="<?php echo vn_h($c['email']); ?>"<?php echo (string)($v['cliente_id'] ?? '') === (string)$c['id'] ? ' selected' : ''; ?>><?php echo vn_h($c['nome']); ?><?php echo $c['doc'] ? ' · ' . vn_h(nf_doc_fmt($c['doc'])) : ''; ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="cb-f full<?php echo $cl('tomador_nome'); ?>" data-campo="tomador_nome" data-rotulo="Nome do cliente"><label for="nfNome">Nome ou razão social *</label><input id="nfNome" name="tomador_nome" value="<?php echo $val('tomador_nome'); ?>" maxlength="180" required autocomplete="off"><?php echo $err('tomador_nome'); ?></div>
                <div class="cb-f<?php echo $cl('tomador_doc'); ?>" data-campo="tomador_doc" data-rotulo="CPF ou CNPJ"><label for="nfDoc">CPF ou CNPJ *</label><input id="nfDoc" name="tomador_doc" value="<?php echo $val('tomador_doc'); ?>" inputmode="numeric" maxlength="18" required placeholder="Somente números"><?php echo $err('tomador_doc'); ?></div>
                <div class="cb-f<?php echo $cl('tomador_im'); ?>" data-campo="tomador_im" data-rotulo="Inscrição municipal"><label for="nfIm">Inscrição municipal <small>(opcional, se o cliente tiver)</small></label><input id="nfIm" name="tomador_im" value="<?php echo $val('tomador_im'); ?>" inputmode="numeric" maxlength="15" placeholder="Só se o cliente te passar"><?php echo $err('tomador_im'); ?></div>
                <div class="cb-f<?php echo $cl('tomador_email'); ?>" data-campo="tomador_email" data-rotulo="E-mail"><label for="nfEmail">E-mail *</label><input id="nfEmail" name="tomador_email" type="email" value="<?php echo $val('tomador_email'); ?>" maxlength="160" required placeholder="cliente@email.com"><?php echo $err('tomador_email'); ?></div>
                <div class="cb-f full<?php echo $cl('tomador_telefone'); ?>" data-campo="tomador_telefone" data-rotulo="Telefone"><label for="nfTel">Telefone com DDD <small>(opcional)</small></label><input id="nfTel" name="tomador_telefone" type="tel" value="<?php echo $val('tomador_telefone'); ?>" inputmode="tel" maxlength="20" placeholder="(11) 91234-5678"><?php echo $err('tomador_telefone'); ?></div>
            </div>
            <div class="nf-sub">Endereço do cliente <span>Digite o CEP e o resto é preenchido sozinho.</span></div>
            <div class="cb-form nf-end">
                <div class="cb-f<?php echo $cl('tomador_cep'); ?>" data-campo="tomador_cep" data-rotulo="CEP"><label for="nfCep">CEP *</label><input id="nfCep" name="tomador_cep" value="<?php echo $val('tomador_cep'); ?>" inputmode="numeric" maxlength="9" required placeholder="00000-000"><?php echo $err('tomador_cep'); ?><small class="nf-dica" data-nf-cep-estado></small></div>
                <div class="cb-f<?php echo $cl('tomador_numero'); ?>" data-campo="tomador_numero" data-rotulo="Número"><label for="nfNumero">Número *</label><input id="nfNumero" name="tomador_numero" value="<?php echo $val('tomador_numero'); ?>" maxlength="20" required placeholder="123 ou S/N"><?php echo $err('tomador_numero'); ?></div>
                <div class="cb-f full<?php echo $cl('tomador_logradouro'); ?>" data-campo="tomador_logradouro" data-rotulo="Rua ou avenida"><label for="nfRua">Rua ou avenida *</label><input id="nfRua" name="tomador_logradouro" value="<?php echo $val('tomador_logradouro'); ?>" maxlength="190" required><?php echo $err('tomador_logradouro'); ?></div>
                <div class="cb-f<?php echo $cl('tomador_complemento'); ?>"><label for="nfCompl">Complemento <small>(opcional)</small></label><input id="nfCompl" name="tomador_complemento" value="<?php echo $val('tomador_complemento'); ?>" maxlength="120"></div>
                <div class="cb-f<?php echo $cl('tomador_bairro'); ?>" data-campo="tomador_bairro" data-rotulo="Bairro"><label for="nfBairro">Bairro *</label><input id="nfBairro" name="tomador_bairro" value="<?php echo $val('tomador_bairro'); ?>" maxlength="120" required><?php echo $err('tomador_bairro'); ?></div>
                <div class="cb-f<?php echo $cl('tomador_cidade'); ?>" data-campo="tomador_cidade" data-rotulo="Cidade"><label for="nfCidade">Cidade *</label><input id="nfCidade" name="tomador_cidade" value="<?php echo $val('tomador_cidade'); ?>" maxlength="120" required><?php echo $err('tomador_cidade'); ?></div>
                <div class="cb-f nf-uf<?php echo $cl('tomador_uf'); ?>" data-campo="tomador_uf" data-rotulo="Estado"><label for="nfUf">Estado *</label>
                    <select id="nfUf" name="tomador_uf" required><option value="">UF</option><?php foreach (NF_UFS as $uf): ?><option value="<?php echo $uf; ?>"<?php echo ($v['tomador_uf'] ?? '') === $uf ? ' selected' : ''; ?>><?php echo $uf; ?></option><?php endforeach; ?></select><?php echo $err('tomador_uf'); ?></div>
                <div class="cb-f<?php echo $cl('tomador_ibge'); ?>" data-campo="tomador_ibge" data-rotulo="Código IBGE da cidade"><label for="nfIbge">Código IBGE da cidade *</label><input id="nfIbge" name="tomador_ibge" value="<?php echo $val('tomador_ibge'); ?>" inputmode="numeric" maxlength="7" required placeholder="7 números"><?php echo $err('tomador_ibge'); ?><small class="nf-dica">Vem junto com o CEP. Se o CEP não achar, digite.</small></div>
            </div>
        </section>

        <section class="nf-card" aria-labelledby="nfS2">
            <header class="nf-card-h"><span class="nf-num">2</span><div><h2 id="nfS2">Serviço</h2><p>O que foi feito e quanto custou. Isso é o que aparece na nota.</p></div></header>
            <div class="cb-form">
                <?php if ($multiEmpresa): ?>
                <div class="cb-f full<?php echo $cl('empresa_id'); ?>" data-campo="empresa_id" data-rotulo="Empresa emissora"><label for="nfEmpresa">Qual empresa está emitindo esta nota? *</label>
                    <select id="nfEmpresa" name="empresa_id" required><?php foreach ($empresas as $e): ?><option value="<?php echo (int)$e['id']; ?>"<?php echo $empresaNovaId === (int)$e['id'] ? ' selected' : ''; ?>><?php echo vn_h($e['nome']); ?></option><?php endforeach; ?></select><?php echo $err('empresa_id'); ?>
                    <small class="nf-dica">Isso decide os serviços disponíveis, os dados fiscais e a sede usados na nota.</small></div>
                <?php else: ?>
                <input type="hidden" name="empresa_id" value="<?php echo (int)$empresaNovaId; ?>">
                <?php endif; ?>
                <div class="cb-f full<?php echo $cl('servico_id'); ?>" data-campo="servico_id" data-rotulo="Serviço"><label for="nfServ">Serviço prestado *</label>
                    <select id="nfServ" name="servico_id" required><option value="">Escolha o serviço…</option><?php foreach ($servicosNova as $s): ?><option value="<?php echo (int)$s['id']; ?>" data-codigo="<?php echo vn_h($s['codigo']); ?>"<?php echo (string)($v['servico_id'] ?? '') === (string)$s['id'] ? ' selected' : ''; ?>><?php echo vn_h($s['nome']); ?> (código <?php echo vn_h($s['codigo']); ?>)</option><?php endforeach; ?></select><?php echo $err('servico_id'); ?>
                    <?php if (!$servicosNova): ?><small class="nf-erro" role="alert">Nenhum serviço cadastrado para esta empresa. <a href="<?php echo vn_h(nf_url('config')); ?>">Cadastre em Configuração</a>.</small><?php endif; ?></div>
                <div class="cb-f full<?php echo $cl('descricao'); ?>" data-campo="descricao" data-rotulo="Descrição do serviço"><label for="nfDesc">Descrição do serviço * <small data-nf-cont>0 / 2000</small></label><textarea id="nfDesc" name="descricao" rows="4" maxlength="2000" required placeholder="Ex.: Instalação de 4 câmeras de segurança e configuração do gravador, conforme pedido nº ..."><?php echo $val('descricao'); ?></textarea><?php echo $err('descricao'); ?></div>
                <div class="cb-f<?php echo $cl('valor'); ?>" data-campo="valor" data-rotulo="Valor"><label for="nfValor">Valor do serviço (R$) *</label><input id="nfValor" name="valor" value="<?php echo $val('valor'); ?>" inputmode="numeric" required autocomplete="off" placeholder="0,00"><?php echo $err('valor'); ?></div>
                <div class="cb-f<?php echo $cl('competencia'); ?>" data-campo="competencia" data-rotulo="Data do serviço"><label for="nfComp">Data em que o serviço foi feito *</label><input id="nfComp" name="competencia" type="date" value="<?php echo vn_h($competencia); ?>" max="<?php echo vn_h($hoje); ?>" required><?php echo $err('competencia'); ?></div>
                <div class="cb-f<?php echo $cl('local_ibge'); ?>" data-campo="local_ibge" data-rotulo="Local do serviço"><label for="nfLocalTipo">Onde o serviço foi feito *</label>
                    <select id="nfLocalTipo" data-nf-local-tipo><option value="sede" data-nf-sede-opt><?php echo vn_h($sedeLabel); ?></option><option value="cliente">Na cidade do cliente</option><option value="outro">Outra cidade (digitar o código IBGE)</option></select>
                    <input type="hidden" name="local_ibge" id="nfLocal" value="<?php echo vn_h($localIbge); ?>">
                    <input id="nfLocalOutro" inputmode="numeric" maxlength="7" placeholder="Código IBGE (7 números)" hidden aria-label="Código IBGE do município onde o serviço foi feito"><?php echo $err('local_ibge'); ?></div>
                <fieldset class="cb-f nf-radios<?php echo $cl('iss_retido'); ?>" data-campo="iss_retido" data-rotulo="ISS retido"><legend class="lbl">O ISS fica retido pelo cliente? *</legend>
                    <label class="nf-radio"><input type="radio" name="iss_retido" value="0"<?php echo (string)($v['iss_retido'] ?? '') === '0' ? ' checked' : ''; ?>><span>Não <small>(o mais comum: a VN paga o imposto no Simples)</small></span></label>
                    <label class="nf-radio"><input type="radio" name="iss_retido" value="1"<?php echo (string)($v['iss_retido'] ?? '') === '1' ? ' checked' : ''; ?>><span>Sim <small>(o cliente desconta e paga o ISS)</small></span></label>
                    <small class="nf-dica">Dica da contadora: o ISS normalmente é recolhido pelo Simples (DAS) &mdash; mas quando o serviço é feito <strong>fora de Santo André</strong>, costuma ter <strong>2% retido pelo cliente</strong>. Confira antes de emitir.</small>
                    <?php echo $err('iss_retido'); ?></fieldset>
            </div>
        </section>

        <section class="nf-card" aria-labelledby="nfS3">
            <header class="nf-card-h"><span class="nf-num">3</span><div><h2 id="nfS3">Cobrança</h2><p>Ao emitir a nota, uma cobrança é criada em <strong>Outras cobranças</strong> (separada das mensalidades e vendas).</p></div></header>
            <div class="cb-form">
                <div class="cb-f<?php echo $cl('cob_vencimento'); ?>" data-campo="cob_vencimento" data-rotulo="Vencimento"><label for="nfVenc">Vencimento *</label><input id="nfVenc" name="cob_vencimento" type="date" value="<?php echo vn_h($venc); ?>" required><?php echo $err('cob_vencimento'); ?></div>
                <div class="cb-f<?php echo $cl('cob_forma'); ?>" data-campo="cob_forma" data-rotulo="Forma de pagamento"><label for="nfForma">Como o cliente vai pagar *</label>
                    <select id="nfForma" name="cob_forma" required><option value="">Escolha…</option><?php foreach (NF_FORMAS as $k => $rot): ?><option value="<?php echo $k; ?>"<?php echo $forma === $k ? ' selected' : ''; ?>><?php echo vn_h($rot); ?></option><?php endforeach; ?></select><?php echo $err('cob_forma'); ?></div>
                <div class="cb-f full"><label for="nfObs">Observação da cobrança <small>(opcional, só você vê)</small></label><input id="nfObs" name="cob_obs" value="<?php echo $val('cob_obs'); ?>" maxlength="500"></div>
            </div>
        </section>
    </div>

    <aside class="nf-side" aria-label="Resumo da nota">
        <div class="nf-resumo">
            <h3>Resumo</h3>
            <dl>
                <div><dt>Cliente</dt><dd data-nf-r="cliente">—</dd></div>
                <div><dt>Serviço</dt><dd data-nf-r="servico">—</dd></div>
                <div><dt>Vencimento</dt><dd data-nf-r="venc">—</dd></div>
                <div class="total"><dt>Valor da nota</dt><dd data-nf-r="valor">R$ 0,00</dd></div>
            </dl>
            <div class="nf-faltam" data-nf-faltam aria-live="polite"></div>
            <button type="submit" class="cb-btn pri nf-emitir" data-nf-emitir><span class="material-symbols-outlined" aria-hidden="true">send</span>Conferir e emitir</button>
            <p class="nf-aviso"><?php echo $ambiente === 'producao' ? 'Você está em <strong>produção</strong>: a nota vale de verdade.' : 'Ambiente de <strong>teste</strong>: a nota não tem valor fiscal.'; ?></p>
        </div>
    </aside>

    <div class="nf-bottom" aria-hidden="false">
        <div class="nf-bottom-in"><span class="nf-bottom-txt" data-nf-faltam-mini></span><button type="submit" class="cb-btn pri" data-nf-emitir><span class="material-symbols-outlined" aria-hidden="true">send</span>Conferir e emitir</button></div>
    </div>
</form>

<dialog class="cb-sheet largo" id="nfDlgConferir" aria-labelledby="nfConfTit"><div class="cb-sheet-in">
    <div class="cb-sheet-head"><h3 id="nfConfTit">Conferir antes de emitir<small>Revise os dados. Depois de autorizada, a nota só sai com cancelamento.</small></h3><button type="button" class="cb-x" data-nf-fechar aria-label="Fechar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></div>
    <div class="cb-sheet-body">
        <div class="vn-alert <?php echo $ambiente === 'producao' ? 'warn' : 'info'; ?>"><span><?php echo $ambiente === 'producao' ? '<strong>Produção:</strong> esta nota vai de verdade para a prefeitura e vale como documento fiscal.' : '<strong>Teste:</strong> esta nota não tem valor fiscal.'; ?></span></div>
        <dl class="nf-dl" data-nf-conferir></dl>
        <div class="vn-alert err" data-nf-conf-erro hidden role="alert"></div>
    </div>
    <div class="cb-sheet-foot"><button type="button" class="cb-btn" data-nf-fechar>Voltar e editar</button><button type="button" class="cb-btn pri push" data-nf-confirmar><span class="material-symbols-outlined" aria-hidden="true">send</span>Emitir nota agora</button></div>
</div></dialog>
<?php endif; /* fim aba nova */ ?>

<?php
/* ============================================================== ABA: OUTRAS COBRANÇAS */
if ($aba === 'cobrancas'):
    $segC = ['abertas' => 'Em aberto', 'atrasadas' => 'Atrasadas', 'pagas' => 'Pagas', 'canceladas' => 'Canceladas', 'todas' => 'Todas'];
?>
<p class="nf-nota-sep"><span class="material-symbols-outlined" aria-hidden="true">info</span><span>Estas são as cobranças geradas pelas notas fiscais. Elas ficam <strong>separadas</strong> de Cobranças (mensalidades, vendas de material e PIX avulso) e não entram nos totais de lá.</span></p>
<div class="cb-kpis">
    <a class="cb-kpi" href="<?php echo vn_h(nf_url('cobrancas', ['ver' => 'abertas'])); ?>"><span class="l"><span class="material-symbols-outlined" aria-hidden="true">request_quote</span>A receber</span><span class="v"><?php echo vn_h(vn_money($resumoCob['aberto'] ?? 0)); ?></span><span class="s"><?php echo (int)($resumoCob['qtd_aberta'] ?? 0); ?> cobrança(s) em aberto</span></a>
    <a class="cb-kpi<?php echo (int)($resumoCob['qtd_atrasada'] ?? 0) > 0 ? ' is-danger' : ''; ?>" href="<?php echo vn_h(nf_url('cobrancas', ['ver' => 'atrasadas'])); ?>"><span class="l"><span class="material-symbols-outlined" aria-hidden="true">warning</span>Atrasadas</span><span class="v"><?php echo vn_h(vn_money($resumoCob['atrasado'] ?? 0)); ?></span><span class="s"><?php echo (int)($resumoCob['qtd_atrasada'] ?? 0); ?> vencida(s)</span></a>
    <a class="cb-kpi is-ok" href="<?php echo vn_h(nf_url('cobrancas', ['ver' => 'pagas'])); ?>"><span class="l"><span class="material-symbols-outlined" aria-hidden="true">check_circle</span>Recebido no mês</span><span class="v"><?php echo vn_h(vn_money($resumoCob['recebido_mes'] ?? 0)); ?></span><span class="s"><?php echo (int)($resumoCob['qtd_recebida'] ?? 0); ?> pagamento(s) em <?php echo vn_h(date('m/Y')); ?></span></a>
</div>

<div class="nf-barra">
    <nav class="cb-seg" aria-label="Filtrar cobranças">
        <?php foreach ($segC as $k => $rot): ?><a href="<?php echo vn_h(nf_url('cobrancas', array_filter(['ver' => $k === 'abertas' ? '' : $k, 'q' => $q, 'empresa' => $empFiltro > 0 ? $empFiltro : '']))); ?>"<?php echo $k === $verCob ? ' aria-pressed="true"' : ' aria-pressed="false"'; ?>><?php echo vn_h($rot); ?></a><?php endforeach; ?>
    </nav>
    <form class="nf-busca" method="get" action="notas-fiscais.php" role="search">
        <input type="hidden" name="aba" value="cobrancas"><?php if ($verCob !== 'abertas'): ?><input type="hidden" name="ver" value="<?php echo vn_h($verCob); ?>"><?php endif; ?>
        <span class="material-symbols-outlined" aria-hidden="true">search</span>
        <input type="search" name="q" value="<?php echo vn_h($q); ?>" placeholder="Buscar por cliente" aria-label="Buscar cobrança" autocomplete="off">
    </form>
    <?php if ($multiEmpresa): ?>
    <form class="nf-filtro-emp" method="get" action="notas-fiscais.php">
        <input type="hidden" name="aba" value="cobrancas"><?php if ($verCob !== 'abertas'): ?><input type="hidden" name="ver" value="<?php echo vn_h($verCob); ?>"><?php endif; ?>
        <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?php echo vn_h($q); ?>"><?php endif; ?>
        <select name="empresa" aria-label="Filtrar por empresa" onchange="if(this.form.requestSubmit){this.form.requestSubmit();}else{this.form.submit();}">
            <option value="0">Todas as empresas</option>
            <?php foreach ($empresas as $e): ?><option value="<?php echo (int)$e['id']; ?>"<?php echo $empFiltro === (int)$e['id'] ? ' selected' : ''; ?>><?php echo vn_h($e['nome']); ?></option><?php endforeach; ?>
        </select>
    </form>
    <?php endif; ?>
</div>

<?php if (!$cobrancas): ?>
    <div class="cb-empty"><span class="material-symbols-outlined" aria-hidden="true">price_check</span><strong>Nenhuma cobrança aqui</strong><span>Cada nota emitida cria uma cobrança nesta aba.</span></div>
<?php else: ?>
    <div class="cb-list nf-lista">
    <?php foreach ($cobrancas as $c):
        $est = nf_cob_estado($c, $hoje);
        $rotEst = ['aberta' => 'Em aberto', 'atrasada' => 'Atrasada', 'paga' => 'Paga', 'cancelada' => 'Cancelada'][$est];
        $clsEst = ['aberta' => 'info', 'atrasada' => 'bad', 'paga' => 'ok', 'cancelada' => 'mute'][$est];
        $dias = (int)floor((strtotime($hoje) - strtotime((string)$c['vencimento'])) / 86400);
        $wa = vn_wa_link($c['telefone'], 'Olá, ' . $c['cliente_nome'] . '! Passando para lembrar da cobrança de ' . vn_money($c['valor']) . ($c['numero_nfse'] ? ' (nota fiscal nº ' . $c['numero_nfse'] . ')' : '') . ' com vencimento em ' . date('d/m/Y', strtotime((string)$c['vencimento'])) . '. Forma de pagamento: ' . (NF_FORMAS[$c['forma']] ?? $c['forma']) . '. VN System.');
    ?>
        <article class="cb-row nf-cob is-<?php echo $est === 'atrasada' ? 'atrasada' : ($est === 'paga' ? 'paga' : 'aberta'); ?>">
            <div class="cb-ico"><span class="material-symbols-outlined" aria-hidden="true"><?php echo $est === 'paga' ? 'check_circle' : ($est === 'cancelada' ? 'close' : ($est === 'atrasada' ? 'warning' : 'schedule')); ?></span></div>
            <div class="cb-main">
                <button type="button" class="cb-name" data-nf-abrir="nfCob<?php echo (int)$c['id']; ?>"><?php echo vn_h($c['cliente_nome']); ?></button>
                <span class="nf-st nf-st-<?php echo $clsEst; ?>"><?php echo $rotEst; ?></span>
                <div class="cb-sub"><?php echo $multiEmpresa ? vn_h($empresasPorId[(int)$c['empresa_id']] ?? '?') . ' · ' : ''; ?><?php echo $c['numero_nfse'] ? 'Nota nº ' . vn_h($c['numero_nfse']) . ' · ' : ($c['nota_status'] !== 'autorizada' ? 'Nota ' . vn_h(nf_status_rotulo((string)$c['nota_status'])[0]) . ' · ' : ''); ?><?php echo vn_h($c['servico_nome']); ?> · <?php echo vn_h(NF_FORMAS[$c['forma']] ?? $c['forma']); ?></div>
            </div>
            <div class="cb-when"><span class="cb-valor"><?php echo vn_h(vn_money($c['valor'])); ?></span><span class="cb-venc <?php echo $est === 'atrasada' ? 'atrasada' : ($est === 'paga' ? 'paga' : ''); ?>"><?php echo $est === 'paga' ? 'Pago em ' . vn_h(vn_date_br($c['pago_em'])) : ($est === 'cancelada' ? 'Cancelada' : 'Vence ' . vn_h(vn_date_br($c['vencimento'])) . ($est === 'atrasada' ? ' · ' . $dias . ' dia(s)' : '')); ?></span></div>
            <div class="cb-acts">
                <?php if ($est === 'aberta' || $est === 'atrasada'): ?>
                    <button type="button" class="cb-btn sm ok" data-nf-pagar="<?php echo (int)$c['id']; ?>" data-nome="<?php echo vn_h($c['cliente_nome']); ?>" data-valor="<?php echo vn_h(vn_money($c['valor'])); ?>" data-forma="<?php echo vn_h($c['forma']); ?>"><span class="material-symbols-outlined" aria-hidden="true">check</span>Paga</button>
                    <a class="cb-btn sm" href="<?php echo vn_h($wa); ?>" target="_blank" rel="noopener" aria-label="Cobrar no WhatsApp"><span class="material-symbols-outlined" aria-hidden="true">chat</span></a>
                <?php endif; ?>
                <button type="button" class="cb-btn sm icon" data-nf-abrir="nfCob<?php echo (int)$c['id']; ?>" aria-label="Ver detalhes"><span class="material-symbols-outlined" aria-hidden="true">chevron_right</span></button>
            </div>
        </article>
    <?php endforeach; ?>
    </div>

    <?php foreach ($cobrancas as $c): $est = nf_cob_estado($c, $hoje); $editavel = $c['status'] === 'aberta'; ?>
    <dialog class="cb-sheet" id="nfCob<?php echo (int)$c['id']; ?>" aria-labelledby="nfCobT<?php echo (int)$c['id']; ?>"><div class="cb-sheet-in">
        <form method="post" class="cb-sheet-form">
            <input type="hidden" name="acao" value="cob_editar"><input type="hidden" name="cob_id" value="<?php echo (int)$c['id']; ?>"><input type="hidden" name="ver" value="<?php echo vn_h($verCob); ?>">
            <div class="cb-sheet-head"><h3 id="nfCobT<?php echo (int)$c['id']; ?>"><?php echo vn_h($c['cliente_nome']); ?><small><?php echo vn_h(vn_money($c['valor'])); ?> · <?php echo $c['numero_nfse'] ? 'nota nº ' . vn_h($c['numero_nfse']) : 'nota sem número ainda'; ?></small></h3><button type="button" class="cb-x" data-nf-fechar aria-label="Fechar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></div>
            <div class="cb-sheet-body">
                <?php if ($c['status'] === 'paga'): ?><div class="vn-alert ok">Paga em <?php echo vn_h(vn_date_br($c['pago_em'])); ?><?php echo $c['pago_forma'] ? ' · ' . vn_h(NF_FORMAS[$c['pago_forma']] ?? $c['pago_forma']) : ''; ?>.</div><?php endif; ?>
                <?php if ($c['status'] === 'cancelada'): ?><div class="vn-alert warn">Esta cobrança foi cancelada porque a nota foi recusada ou cancelada.</div><?php endif; ?>
                <div class="cb-form">
                    <div class="cb-f"><label>Vencimento<?php echo $editavel ? ' *' : ''; ?></label><input name="vencimento" type="date" value="<?php echo vn_h($c['vencimento']); ?>" <?php echo $editavel ? 'required' : 'disabled'; ?>></div>
                    <div class="cb-f"><label>Forma de pagamento<?php echo $editavel ? ' *' : ''; ?></label><select name="forma" <?php echo $editavel ? 'required' : 'disabled'; ?>><?php foreach (NF_FORMAS as $k => $rot): ?><option value="<?php echo $k; ?>"<?php echo $c['forma'] === $k ? ' selected' : ''; ?>><?php echo vn_h($rot); ?></option><?php endforeach; ?></select></div>
                    <div class="cb-f full"><label>Observação</label><input name="observacao" value="<?php echo vn_h((string)$c['observacao']); ?>" maxlength="500" <?php echo $editavel ? '' : 'disabled'; ?>></div>
                </div>
            </div>
            <div class="cb-sheet-foot">
                <?php if ($editavel): ?><button type="submit" class="cb-btn pri"><span class="material-symbols-outlined" aria-hidden="true">check</span>Salvar</button>
                    <button type="button" class="cb-btn ok" data-nf-pagar="<?php echo (int)$c['id']; ?>" data-nome="<?php echo vn_h($c['cliente_nome']); ?>" data-valor="<?php echo vn_h(vn_money($c['valor'])); ?>" data-forma="<?php echo vn_h($c['forma']); ?>"><span class="material-symbols-outlined" aria-hidden="true">payments</span>Marcar como paga</button>
                <?php elseif ($c['status'] === 'paga'): ?>
                    <button type="submit" class="cb-btn" formaction="notas-fiscais.php" name="acao" value="cob_desfazer" data-confirm="Desfazer o pagamento? A cobrança volta para &quot;em aberto&quot;."><span class="material-symbols-outlined" aria-hidden="true">history</span>Desfazer pagamento</button>
                <?php endif; ?>
                <button type="button" class="cb-btn push" data-nf-fechar>Fechar</button>
            </div>
        </form>
    </div></dialog>
    <?php endforeach; ?>

    <dialog class="cb-sheet" id="nfDlgPagar" aria-labelledby="nfPagTit"><div class="cb-sheet-in">
        <form method="post" class="cb-sheet-form" data-nf-form-pagar>
            <input type="hidden" name="acao" value="cob_pagar"><input type="hidden" name="cob_id" value="0"><input type="hidden" name="ver" value="<?php echo vn_h($verCob); ?>">
            <div class="cb-sheet-head"><h3 id="nfPagTit">Registrar pagamento<small data-nf-pag-resumo></small></h3><button type="button" class="cb-x" data-nf-fechar aria-label="Fechar"><span class="material-symbols-outlined" aria-hidden="true">close</span></button></div>
            <div class="cb-sheet-body"><div class="cb-form">
                <div class="cb-f"><label for="nfPagoEm">Data do pagamento *</label><input id="nfPagoEm" name="pago_em" type="date" required max="<?php echo vn_h($hoje); ?>" value="<?php echo vn_h($hoje); ?>"></div>
                <div class="cb-f"><label for="nfPagoForma">Como pagou? *</label><select id="nfPagoForma" name="pago_forma" required><option value="">Escolha…</option><?php foreach (NF_FORMAS as $k => $rot): ?><option value="<?php echo $k; ?>"><?php echo vn_h($rot); ?></option><?php endforeach; ?></select></div>
            </div></div>
            <div class="cb-sheet-foot"><button type="button" class="cb-btn" data-nf-fechar>Voltar</button><button type="submit" class="cb-btn ok push"><span class="material-symbols-outlined" aria-hidden="true">check</span>Confirmar pagamento</button></div>
        </form>
    </div></dialog>
<?php endif; ?>
<?php endif; /* fim aba cobrancas */ ?>

<?php
/* ============================================================== ABA: CONFIGURAÇÃO */
if ($aba === 'config'):
    $cfg = nf_cfg_all(true);
    $mH = nf_token_mascara((string)($empresaAtiva['token_homologacao'] ?? ''));
    $mP = nf_token_mascara((string)($empresaAtiva['token_producao'] ?? ''));
    $opS = (string)$empresaAtiva['opcao_simples']; $rgS = (string)$empresaAtiva['regime_sn']; $reS = (string)$empresaAtiva['regime_especial'];
?>
<div class="nf-config">
    <section class="nf-card">
        <header class="nf-card-h"><span class="nf-num"><span class="material-symbols-outlined" aria-hidden="true">apartment</span></span><div><h2>Empresa</h2><p>Todas usam a mesma conta na Focus, mas cada uma tem seu próprio cadastro, token, serviços, notas e cobranças - trocar aqui não mistura nada.</p></div></header>
        <form method="post" action="notas-fiscais.php?aba=config" class="cb-form">
            <input type="hidden" name="acao" value="empresa_selecionar">
            <div class="cb-f full"><label for="nfEmpSel">Empresa em uso agora</label>
                <select id="nfEmpSel" name="empresa_id">
                    <?php foreach ($empresas as $e): ?>
                        <option value="<?php echo (int)$e['id']; ?>"<?php echo (int)$e['id'] === (int)$empresaAtiva['id'] ? ' selected' : ''; ?>><?php echo vn_h($e['nome']); ?> · CNPJ <?php echo vn_h(nf_doc_fmt($e['cnpj'])); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="cb-f full"><button type="submit" class="cb-btn pri"><span class="material-symbols-outlined" aria-hidden="true">sync_alt</span>Trocar empresa</button></div>
        </form>
        <details class="nf-avancado">
            <summary>+ Cadastrar nova empresa</summary>
            <form method="post" action="notas-fiscais.php?aba=config" enctype="multipart/form-data" class="cb-form">
                <input type="hidden" name="acao" value="empresa_cadastrar">
                <div class="cb-f full"><label for="neTokM">Token Master da conta Focus <small>(painel Focus → Minha Conta; só pra cadastrar empresa nova, é diferente do token de cada empresa)</small></label><input id="neTokM" name="token_master" type="password" autocomplete="new-password" placeholder="<?php echo trim(nf_cfg('token_master')) !== '' ? 'Salvo (deixe em branco para manter)' : 'Cole o Token Master aqui'; ?>" spellcheck="false"></div>
                <div class="cb-f"><label for="neNome">Razão social *</label><input id="neNome" name="nome" maxlength="180" required></div>
                <div class="cb-f"><label for="neCnpj">CNPJ *</label><input id="neCnpj" name="cnpj" inputmode="numeric" maxlength="18" required placeholder="00.000.000/0000-00"></div>
                <div class="cb-f"><label for="neMunNome">Município *</label><input id="neMunNome" name="municipio_nome" maxlength="120" required placeholder="Santo André"></div>
                <div class="cb-f"><label for="neUf">UF *</label><input id="neUf" name="uf" maxlength="2" required placeholder="SP" style="text-transform:uppercase"></div>
                <div class="cb-f"><label for="neMunIbge">Município (código IBGE) *</label><input id="neMunIbge" name="municipio_ibge" inputmode="numeric" maxlength="7" required placeholder="3547809"></div>
                <div class="cb-f"><label for="neCep">CEP</label><input id="neCep" name="cep" inputmode="numeric" maxlength="9"></div>
                <div class="cb-f"><label for="neLog">Logradouro</label><input id="neLog" name="logradouro" maxlength="190"></div>
                <div class="cb-f"><label for="neNum">Número</label><input id="neNum" name="numero" maxlength="20"></div>
                <div class="cb-f"><label for="neCompl">Complemento</label><input id="neCompl" name="complemento" maxlength="120"></div>
                <div class="cb-f"><label for="neBairro">Bairro</label><input id="neBairro" name="bairro" maxlength="120"></div>
                <div class="cb-f"><label for="neTel">Telefone</label><input id="neTel" name="telefone" inputmode="tel" maxlength="30"></div>
                <div class="cb-f"><label for="neEmail">E-mail</label><input id="neEmail" name="email" type="email" maxlength="160"></div>
                <div class="cb-f"><label for="neIe">Inscrição Estadual</label><input id="neIe" name="inscricao_estadual" inputmode="numeric" maxlength="20"></div>
                <div class="cb-f"><label for="neIm">Inscrição Municipal</label><input id="neIm" name="inscricao_municipal" inputmode="numeric" maxlength="20"></div>
                <div class="cb-f"><label for="neRespNome">Responsável (nome)</label><input id="neRespNome" name="nome_responsavel" maxlength="180"></div>
                <div class="cb-f"><label for="neRespCpf">Responsável (CPF)</label><input id="neRespCpf" name="cpf_responsavel" inputmode="numeric" maxlength="14"></div>
                <div class="cb-f"><label for="neRegFocus">Regime tributário (cadastro na Focus)</label><select id="neRegFocus" name="regime_tributario"><option value="1" selected>1 — Simples Nacional</option><option value="2">2 — Simples Nacional, excesso sublimite</option><option value="3">3 — Regime Normal</option><option value="4">4 — Simples Nacional MEI</option></select></div>
                <div class="cb-f"><label for="neOp">Opção pelo Simples Nacional (usado na nota)</label><select id="neOp" name="opcao_simples"><option value="3" selected>3 — Microempresa / Pequeno porte (ME/EPP)</option><option value="2">2 — MEI</option><option value="1">1 — Não optante</option></select></div>
                <div class="cb-f"><label for="neRg">Regime de apuração dos tributos</label><select id="neRg" name="regime_sn"><option value="1" selected>1 — Federais e ISS pelo Simples Nacional</option><option value="2">2 — Federais pelo Simples; ISS pela NFS-e</option><option value="3">3 — Federais e ISS pela NFS-e</option></select></div>
                <div class="cb-f full"><label for="neCert">Certificado digital (.pfx/.p12) <small>(opcional aqui - também pode ser enviado direto no painel da Focus)</small></label><input id="neCert" name="certificado" type="file" accept=".pfx,.p12"></div>
                <div class="cb-f full"><label for="neCertSenha">Senha do certificado <small>(só se enviar o certificado acima)</small></label><input id="neCertSenha" name="senha_certificado" type="password" autocomplete="new-password"></div>
                <div class="cb-f full"><button type="submit" class="cb-btn pri"><span class="material-symbols-outlined" aria-hidden="true">add_business</span>Cadastrar na Focus</button></div>
            </form>
        </details>
    </section>
    <form method="post" class="nf-card" data-nf-form-config action="notas-fiscais.php?aba=config">
        <input type="hidden" name="acao" value="cfg_salvar">
        <header class="nf-card-h"><span class="nf-num"><span class="material-symbols-outlined" aria-hidden="true">tune</span></span><div><h2>Ligação com a Focus NFe</h2><p>É a Focus quem fala com a prefeitura. Cada empresa tem o seu próprio token na Focus: cole aqui o token de <strong><?php echo vn_h($empresaAtiva['nome']); ?></strong> (painel da Focus → essa empresa → Tokens).</p></div></header>
        <div class="cb-form">
            <fieldset class="cb-f full nf-radios"><legend class="lbl">Ambiente em uso *</legend>
                <label class="nf-radio"><input type="radio" name="ambiente" value="homologacao"<?php echo $ambiente === 'homologacao' ? ' checked' : ''; ?>><span>Teste (homologação) <small>as notas não têm valor fiscal. Use para testar à vontade.</small></span></label>
                <label class="nf-radio"><input type="radio" name="ambiente" value="producao"<?php echo $ambiente === 'producao' ? ' checked' : ''; ?>><span>Produção <small>as notas valem de verdade. Só ligue depois de testar e de a prefeitura/contador liberar.</small></span></label>
            </fieldset>
            <div class="cb-f full"><label for="nfTokH">Token de teste (homologação)</label>
                <div class="nf-tok"><input id="nfTokH" name="token_homologacao" type="password" autocomplete="new-password" placeholder="<?php echo $mH !== '' ? 'Salvo: ' . vn_h($mH) . ' (deixe em branco para manter)' : 'Cole o token aqui'; ?>" spellcheck="false"><button type="button" class="cb-btn sm" data-nf-ver-token aria-label="Mostrar ou esconder o token"><span class="material-symbols-outlined" aria-hidden="true">visibility</span></button></div>
                <?php if ($mH !== ''): ?><label class="nf-chk"><input type="checkbox" name="token_homologacao_remover" value="1"> Apagar o token de teste salvo</label><?php endif; ?></div>
            <div class="cb-f full"><label for="nfTokP">Token de produção</label>
                <div class="nf-tok"><input id="nfTokP" name="token_producao" type="password" autocomplete="new-password" placeholder="<?php echo $mP !== '' ? 'Salvo: ' . vn_h($mP) . ' (deixe em branco para manter)' : 'Só quando for emitir de verdade'; ?>" spellcheck="false"><button type="button" class="cb-btn sm" data-nf-ver-token aria-label="Mostrar ou esconder o token"><span class="material-symbols-outlined" aria-hidden="true">visibility</span></button></div>
                <?php if ($mP !== ''): ?><label class="nf-chk"><input type="checkbox" name="token_producao_remover" value="1"> Apagar o token de produção salvo</label><?php endif; ?>
                <small>Os tokens ficam guardados só no banco de dados do sistema e nunca aparecem inteiros na tela.</small></div>
        </div>

        <div class="nf-sub">Dados de <?php echo vn_h($empresaAtiva['nome']); ?> <span>CNPJ <?php echo vn_h(nf_doc_fmt($empresaAtiva['cnpj'])); ?></span></div>
        <div class="cb-form">
            <div class="cb-f"><label for="nfIm">Inscrição Municipal <small>(opcional)</small></label><input id="nfIm" name="inscricao_municipal" value="<?php echo vn_h((string)($empresaAtiva['inscricao_municipal'] ?? '')); ?>" inputmode="numeric" maxlength="20" placeholder="Número da prefeitura (deixe em branco se não tiver)"><small>Deixe em branco se a prefeitura recusar a nota com IM sem estar cadastrada com informações complementares no CNC da NFS-e nacional (foi o caso de Santo André). Só preencha se o contador confirmar que precisa.</small></div>
            <div class="cb-f"><label for="nfMun">Município da empresa (IBGE) *</label><input id="nfMun" name="municipio_ibge" value="<?php echo vn_h((string)$empresaAtiva['municipio_ibge']); ?>" inputmode="numeric" maxlength="7" required><small>Santo André/SP = 3547809.</small></div>
        </div>
        <details class="nf-avancado"><summary>Avançado (o contador confirma; o padrão já serve para ME no Simples)</summary>
            <div class="cb-form">
                <div class="cb-f"><label for="nfOp">Opção pelo Simples Nacional</label><select id="nfOp" name="opcao_simples"><option value="3"<?php echo $opS === '3' ? ' selected' : ''; ?>>3 — Microempresa / Pequeno porte (ME/EPP)</option><option value="2"<?php echo $opS === '2' ? ' selected' : ''; ?>>2 — MEI</option><option value="1"<?php echo $opS === '1' ? ' selected' : ''; ?>>1 — Não optante</option></select></div>
                <div class="cb-f"><label for="nfRg">Regime de apuração dos tributos <small>(usado quando o ISS NÃO é retido pelo cliente; se for retido, a nota já muda sozinha pro regime 2)</small></label><select id="nfRg" name="regime_sn"><option value="1"<?php echo $rgS === '1' ? ' selected' : ''; ?>>1 — Federais e ISS pelo Simples Nacional</option><option value="2"<?php echo $rgS === '2' ? ' selected' : ''; ?>>2 — Federais pelo Simples; ISS pela NFS-e</option><option value="3"<?php echo $rgS === '3' ? ' selected' : ''; ?>>3 — Federais e ISS pela NFS-e</option></select></div>
                <div class="cb-f"><label for="nfRe">Regime especial de tributação</label><select id="nfRe" name="regime_especial"><?php foreach (['0' => '0 — Nenhum', '1' => '1 — Ato cooperado', '2' => '2 — Estimativa', '3' => '3 — Microempresa municipal', '4' => '4 — Notário ou registrador', '5' => '5 — Profissional autônomo', '6' => '6 — Sociedade de profissionais', '9' => '9 — Outros'] as $k => $rot): ?><option value="<?php echo $k; ?>"<?php echo $reS === (string)$k ? ' selected' : ''; ?>><?php echo vn_h($rot); ?></option><?php endforeach; ?></select></div>
                <div class="cb-f full"><label for="nfExtra">Campos extras enviados em toda nota <small>(só se a Focus ou a prefeitura pedir)</small></label><textarea id="nfExtra" name="payload_extra" rows="3" spellcheck="false" placeholder='{"campo": "valor"}'><?php echo vn_h($cfg['payload_extra'] ?? ''); ?></textarea><small>JSON simples. Entra por cima dos campos normais. Deixe vazio se não souber.</small></div>
            </div>
        </details>
        <div class="nf-card-f"><button type="submit" class="cb-btn pri"><span class="material-symbols-outlined" aria-hidden="true">check</span>Salvar configuração</button></div>
    </form>

    <section class="nf-card">
        <header class="nf-card-h"><span class="nf-num"><span class="material-symbols-outlined" aria-hidden="true">receipt_long</span></span><div><h2>Numeração da nota em produção</h2><p>A VN System já emite nota fiscal de verdade por <strong>outro sistema</strong>. Pra esse app nunca repetir um número que o outro sistema já usou, troque a série da NFSe Nacional aqui pra uma diferente (ex.: 2) antes de ligar produção. Usa o <strong>token de produção</strong> salvo acima.</p></div></header>
        <div class="nf-card-f">
            <form method="post" action="notas-fiscais.php?aba=config"><input type="hidden" name="acao" value="focus_serie_consultar"><button type="submit" class="cb-btn sm"><span class="material-symbols-outlined" aria-hidden="true">search</span>Consultar série atual na Focus</button></form>
        </div>
        <div class="cb-form">
            <div class="cb-f"><label for="nfSerieNova">Nova série da NFSe Nacional (produção)</label><input id="nfSerieNova" form="nfSerieForm" name="serie_nova" inputmode="numeric" maxlength="5" placeholder="Ex.: 2"></div>
        </div>
        <form method="post" action="notas-fiscais.php?aba=config" id="nfSerieForm" class="nf-card-f" data-danger data-confirm="Trocar a série da NFSe Nacional em produção na Focus? Isso muda o cadastro da empresa lá, não só aqui no app."><input type="hidden" name="acao" value="focus_serie_definir"><button type="submit" class="cb-btn bad"><span class="material-symbols-outlined" aria-hidden="true">edit</span>Trocar série em produção</button></form>
    </section>

    <section class="nf-card">
        <header class="nf-card-h"><span class="nf-num"><span class="material-symbols-outlined" aria-hidden="true">sell</span></span><div><h2>Serviços da nota</h2><p>O código de tributação nacional (6 números, ex.: 01.07.01) vem da lista de serviços e o contador diz qual usar. O nome é só para você escolher na hora de emitir.</p></div></header>
        <?php if ($servicos && nf_cfg('servicos_conferidos') === '0'): ?>
            <div class="vn-alert warn nf-conf-cod" role="note"><span class="material-symbols-outlined" aria-hidden="true">info</span><span><strong>Serviços cadastrados pelos documentos da VN</strong> (atividades do CNPJ). Os códigos de tributação são <strong>sugestões</strong>: confirme com o contador. Em produção, a emissão só libera depois que você confirmar.
                <form method="post" action="notas-fiscais.php?aba=config" class="nf-conf-form"><input type="hidden" name="acao" value="serv_conferir"><button type="submit" class="cb-btn sm">Já confirmei com o contador</button></form></span></div>
        <?php endif; ?>
        <?php if ($servicos): ?>
            <ul class="nf-servs">
                <?php foreach ($servicos as $s): ?>
                    <li><span><strong><?php echo vn_h($s['nome']); ?></strong><small>Código <?php echo vn_h(substr($s['codigo'], 0, 2) . '.' . substr($s['codigo'], 2, 2) . '.' . substr($s['codigo'], 4, 2)); ?><?php if (!empty($s['cod_mun'])): ?>/<?php echo vn_h($s['cod_mun']); ?><?php endif; ?><?php if (!empty($s['nbs'])): ?> · NBS <?php echo vn_h(substr($s['nbs'], 0, 1) . '.' . substr($s['nbs'], 1, 4) . '.' . substr($s['nbs'], 5, 2) . '.' . substr($s['nbs'], 7, 2)); ?><?php endif; ?><?php if (!empty($s['ind_op'])): ?> · Operação <?php echo vn_h($s['ind_op']); ?><?php endif; ?></small></span>
                        <form method="post" action="notas-fiscais.php?aba=config" data-danger data-confirm="Remover o serviço &quot;<?php echo vn_h($s['nome']); ?>&quot; da lista?"><input type="hidden" name="acao" value="serv_del"><input type="hidden" name="serv_id" value="<?php echo (int)$s['id']; ?>"><button type="submit" class="cb-btn sm bad icon" aria-label="Remover <?php echo vn_h($s['nome']); ?>"><span class="material-symbols-outlined" aria-hidden="true">delete</span></button></form></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?><p class="nf-vazio">Nenhum serviço cadastrado ainda.</p><?php endif; ?>
        <form method="post" action="notas-fiscais.php?aba=config" class="cb-form nf-serv-novo" data-nf-form-serv novalidate>
            <input type="hidden" name="acao" value="serv_add">
            <div class="cb-f"><label for="nfSNome">Nome do serviço *</label><input id="nfSNome" name="nome" maxlength="120" required placeholder="Ex.: Instalação de câmeras (CFTV)"></div>
            <div class="cb-f"><label for="nfSCod">Código de tributação nacional * <small>(6 números)</small></label><input id="nfSCod" name="codigo" inputmode="numeric" maxlength="8" required placeholder="01.07.01"></div>
            <div class="cb-f"><label for="nfSCodMun">Código de tributação municipal <small>(opcional, 3 números)</small></label><input id="nfSCodMun" name="cod_mun" inputmode="numeric" maxlength="3" placeholder="010"></div>
            <div class="cb-f"><label for="nfSNbs">Código NBS <small>(opcional, 9 números)</small></label><input id="nfSNbs" name="nbs" inputmode="numeric" maxlength="12" placeholder="1.2001.60.00"></div>
            <div class="cb-f"><label for="nfSIndOp">Código indicador de operação <small>(opcional, 6 números)</small></label><input id="nfSIndOp" name="ind_op" inputmode="numeric" maxlength="6" placeholder="050201"></div>
            <div class="cb-f full"><button type="submit" class="cb-btn pri"><span class="material-symbols-outlined" aria-hidden="true">add</span>Adicionar serviço</button></div>
        </form>
    </section>
</div>
<p class="nf-diag-link"><a href="notas-diagnostico.php">Diagnóstico das notas</a> · mostra o que o servidor tem (arquivos, banco, tabelas, conexão com a Focus) quando algo não abre.</p>
<?php endif; /* fim aba config */ ?>

</div>
<?php vn_ui_shell_end($ativa); ?>
