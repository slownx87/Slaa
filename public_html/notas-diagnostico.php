<?php
/*
    VN System - Diagnóstico das Notas Fiscais (só admin abre; funcionário e cliente ficam barrados por vn_role_pages).
    Mostra, sem esconder nada, o que o servidor tem: versão do PHP, extensões, arquivos das notas (e se o código deles
    está inteiro), banco de dados e tabelas, últimos erros gravados. Serve para achar a causa quando uma tela não abre.
    Nunca mostra token, senha nem o endereço da pasta da hospedagem.
*/
require_once __DIR__ . '/_vn_orcamento_layout.php';

function nd_limpa($t): string
{
    $raiz = array_filter([__DIR__, (string)($_SERVER['DOCUMENT_ROOT'] ?? '')], function ($x) { return $x !== ''; });
    $t = str_replace($raiz, '...', (string)$t);
    return preg_replace('/\s+/', ' ', strip_tags($t));
}

$linhas = [];   // [grupo, rótulo, ok|aviso|erro, detalhe]
function nd_add(string $grupo, string $rot, string $est, string $det = ''): void
{
    global $linhas;
    $linhas[] = [$grupo, $rot, $est, nd_limpa($det)];
}

/* ---------------------------------------------------------------- ações */
$resultadoAcao = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');
    if ($acao === 'tabelas') {
        try {
            require_once __DIR__ . '/_vn_nf_lib.php';
            nf_ensure_tables();
            $resultadoAcao = 'ok|Tabelas das notas conferidas e criadas com sucesso.';
        } catch (Throwable $e) {
            $resultadoAcao = 'err|Não deu certo: ' . nd_limpa($e->getMessage());
        }
    } elseif ($acao === 'focus') {
        try {
            require_once __DIR__ . '/_vn_nf_lib.php';
            nf_ensure_tables();
            if (nf_token() === '') {
                $resultadoAcao = 'err|Ainda não há token da Focus salvo para o ambiente atual (' . nf_ambiente() . '). Cole o token em Configuração.';
            } else {
                $r = nf_http('GET', '/v2/nfsen/vn-teste-de-conexao');
                if ($r['erro'] !== '') {
                    $resultadoAcao = 'err|' . nd_limpa($r['erro']);
                } elseif (in_array($r['http'], [401, 403], true)) {
                    $resultadoAcao = 'err|A Focus respondeu ' . (int)$r['http'] . ': o token foi recusado. Confira se o token é do ambiente certo (teste ou produção).';
                } elseif ($r['http'] === 404 || ($r['http'] >= 200 && $r['http'] < 300)) {
                    $resultadoAcao = 'ok|Conexão com a Focus funcionando e token aceito (resposta ' . (int)$r['http'] . ').';
                } else {
                    $resultadoAcao = 'err|A Focus respondeu ' . (int)$r['http'] . '. ' . nd_limpa(mb_substr($r['raw'], 0, 300));
                }
            }
        } catch (Throwable $e) {
            $resultadoAcao = 'err|' . nd_limpa($e->getMessage());
        }
    }
}

/* ---------------------------------------------------------------- PHP */
nd_add('PHP', 'Versão do PHP', version_compare(PHP_VERSION, '7.2.0', '>=') ? 'ok' : 'erro', PHP_VERSION . ' (' . PHP_SAPI . ')');
foreach (['pdo_mysql' => 'banco de dados', 'mbstring' => 'textos com acento', 'curl' => 'falar com a Focus', 'json' => 'dados JSON', 'openssl' => 'conexão segura'] as $ext => $para) {
    nd_add('PHP', 'Extensão ' . $ext, extension_loaded($ext) ? 'ok' : 'erro', extension_loaded($ext) ? 'ligada' : 'DESLIGADA - necessária para ' . $para);
}
nd_add('PHP', 'Limite de memória', 'ok', (string)ini_get('memory_limit') . ' · tempo máximo ' . (string)ini_get('max_execution_time') . 's');
nd_add('PHP', 'Mostrar erros na tela', 'ok', ini_get('display_errors') ? 'ligado' : 'desligado (por isso um erro vira página em branco)');
$errLog = (string)ini_get('error_log');
nd_add('PHP', 'Arquivo de erros', 'ok', $errLog !== '' ? $errLog : 'padrão da hospedagem (error_log na pasta do site)');

/* ---------------------------------------------------------------- arquivos */
$arquivos = [
    'notas-fiscais.php', '_vn_nf_page.php', '_vn_nf_lib.php', 'notas-diagnostico.php',
    '_vn_ui.php', '_vn_admin_menu.php', '_vn_orcamento_layout.php', '_vn_security.php',
    'assets/css/vn-notas.css', 'assets/js/vn-notas.js',
];
foreach ($arquivos as $a) {
    $f = __DIR__ . '/' . $a;
    if (!is_file($f)) {
        nd_add('Arquivos', $a, 'erro', 'NÃO ENCONTRADO na pasta do site');
        continue;
    }
    $tam = (int)@filesize($f);
    if (!is_readable($f) || $tam === 0) {
        nd_add('Arquivos', $a, 'erro', $tam === 0 ? 'arquivo vazio' : 'sem permissão de leitura');
        continue;
    }
    $det = number_format($tam, 0, ',', '.') . ' bytes';
    $est = 'ok';
    if (substr($a, -4) === '.php' && function_exists('token_get_all')) {
        try {
            token_get_all((string)file_get_contents($f), defined('TOKEN_PARSE') ? TOKEN_PARSE : 0);
            $det .= ' · código inteiro';
        } catch (Throwable $e) {
            $est = 'erro';
            $det .= ' · CÓDIGO COM ERRO: ' . $e->getMessage() . ' (linha ' . $e->getLine() . ')';
        }
    }
    nd_add('Arquivos', $a, $est, $det);
}

/* ---------------------------------------------------------------- banco */
try {
    $v = vn_fetch_one('SELECT VERSION() AS v, @@sql_mode AS m, @@character_set_database AS cs') ?: [];
    nd_add('Banco', 'Servidor', 'ok', (string)($v['v'] ?? '?') . ' · charset ' . (string)($v['cs'] ?? '?'));
    nd_add('Banco', 'Modo SQL', 'ok', (string)($v['m'] ?? '') !== '' ? (string)$v['m'] : '(padrão)');
    foreach (['innodb_default_row_format' => 'Formato de linha padrão', 'innodb_strict_mode' => 'InnoDB estrito', 'innodb_page_size' => 'Tamanho da página InnoDB'] as $var => $rot) {
        try {
            $r = vn_fetch_one('SELECT @@' . $var . ' AS x');
            nd_add('Banco', $rot, 'ok', (string)($r['x'] ?? '?'));
        } catch (Throwable $e) {
            nd_add('Banco', $rot, 'ok', 'este servidor não informa');
        }
    }
} catch (Throwable $e) {
    nd_add('Banco', 'Conexão', 'erro', $e->getMessage());
}
try {
    vn_exec('CREATE TABLE IF NOT EXISTS vn_nf_diag_tmp (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    vn_exec('DROP TABLE vn_nf_diag_tmp');
    nd_add('Banco', 'Permissão para criar tabelas', 'ok', 'sim');
} catch (Throwable $e) {
    nd_add('Banco', 'Permissão para criar tabelas', 'erro', $e->getMessage());
}
foreach (['vn_nf_config', 'vn_nf_servicos', 'vn_nf_notas', 'vn_nf_cobrancas', 'vn_nf_textos'] as $t) {
    try {
        $existe = vn_fetch_one('SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]);
        if ((int)($existe['c'] ?? 0) === 0) {
            nd_add('Tabelas', $t, 'aviso', 'ainda não existe (é criada ao abrir Notas Fiscais, ou use o botão abaixo)');
            continue;
        }
        $n = vn_fetch_one('SELECT COUNT(*) c FROM `' . $t . '`');
        $rf = vn_fetch_one('SELECT ROW_FORMAT AS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]);
        nd_add('Tabelas', $t, 'ok', 'existe · ' . (int)($n['c'] ?? 0) . ' registro(s) · formato ' . (string)($rf['r'] ?? '?'));
    } catch (Throwable $e) {
        nd_add('Tabelas', $t, 'erro', $e->getMessage());
    }
}

/* ---------------------------------------------------------------- configuração das notas */
try {
    require_once __DIR__ . '/_vn_nf_lib.php';
    nf_ensure_tables();
    nd_add('Configuração', 'Ambiente', 'ok', nf_ambiente() === 'producao' ? 'Produção (nota valendo)' : 'Teste (homologação)');
    nd_add('Configuração', 'Token da Focus', nf_token() !== '' ? 'ok' : 'aviso', nf_token() !== '' ? 'salvo (' . nf_token_mascara(nf_token()) . ')' : 'ainda não salvo para este ambiente');
    $nServ = count(nf_servicos());
    nd_add('Configuração', 'Serviços da nota', $nServ === 0 ? 'aviso' : (nf_cfg('servicos_conferidos') === '0' ? 'aviso' : 'ok'),
        $nServ . ' cadastrado(s)' . (nf_cfg('servicos_conferidos') === '0' ? ' · códigos ainda sem confirmação do contador' : ''));
    $pend = nf_pendencias();
    nd_add('Configuração', 'Pronto para emitir', $pend ? 'aviso' : 'ok', $pend ? implode(' ', $pend) : 'sim');
} catch (Throwable $e) {
    nd_add('Configuração', 'Leitura da configuração', 'erro', $e->getMessage());
}

/* ---------------------------------------------------------------- últimos erros gravados */
$ultimos = [];
foreach (array_unique(array_filter([$errLog !== '' && $errLog[0] === '/' ? $errLog : '', __DIR__ . '/error_log', dirname(__DIR__) . '/error_log'])) as $caminho) {
    if (!@is_file($caminho) || !@is_readable($caminho)) {
        continue;
    }
    $tam = (int)@filesize($caminho);
    $fh = @fopen($caminho, 'rb');
    if (!$fh) {
        continue;
    }
    if ($tam > 400000) {
        fseek($fh, -400000, SEEK_END);
    }
    $txt = (string)stream_get_contents($fh);
    fclose($fh);
    foreach (array_reverse(explode("\n", $txt)) as $ln) {
        if ($ln !== '' && preg_match('/notas-fiscais|_vn_nf_|vn_nf_|notas-diagnostico|nf_[a-z_]+\(/i', $ln)) {
            $ultimos[] = nd_limpa(mb_substr($ln, 0, 500));
            if (count($ultimos) >= 12) {
                break 2;
            }
        }
    }
}

$ativa = 'notas-fiscais';
vn_ui_shell_start('Diagnóstico das Notas', $ativa, [
    'css' => ['assets/css/vn-cobrancas.css'],
    'sub' => 'O que o servidor tem para as Notas Fiscais',
]);
$rotEst = ['ok' => 'OK', 'aviso' => 'Atenção', 'erro' => 'Problema'];
$haErro = false;
foreach ($linhas as $l) {
    if ($l[2] === 'erro') { $haErro = true; }
}
?>
<style>
.nd { max-width: 860px; }
.nd h2 { font-size: 1rem; margin: 22px 0 8px; }
.nd .lin { display: flex; gap: 10px; align-items: flex-start; padding: 9px 12px; border: 1px solid var(--vn-border, rgba(127,127,127,.28)); border-radius: 10px; margin-bottom: 6px; }
.nd .sel { flex: 0 0 74px; text-align: center; font-size: .72rem; font-weight: 700; text-transform: uppercase; border-radius: 999px; padding: 3px 0; }
.nd .sel.ok { background: #e3f6e8; color: #17692f; }
.nd .sel.aviso { background: #fff3d6; color: #8a5a00; }
.nd .sel.erro { background: #fdecea; color: #b3261e; }
.nd .rot { flex: 1; min-width: 0; font-weight: 600; word-break: break-word; }
.nd .rot small { display: block; font-weight: 400; opacity: .8; word-break: break-word; }
.nd pre { white-space: pre-wrap; word-break: break-word; font-size: .78rem; padding: 10px 12px; border: 1px solid var(--vn-border, rgba(127,127,127,.28)); border-radius: 10px; margin: 0 0 6px; }
.nd form { display: inline-block; margin: 6px 8px 0 0; }
.nd .res { padding: 11px 14px; border-radius: 10px; margin-bottom: 12px; }
.nd .res.ok { background: #e3f6e8; color: #17692f; }
.nd .res.err { background: #fdecea; color: #b3261e; }
</style>
<div class="nd">
<?php if ($resultadoAcao !== ''): [$rt, $rm] = explode('|', $resultadoAcao, 2); ?>
    <div class="res <?php echo $rt === 'ok' ? 'ok' : 'err'; ?>" role="status"><?php echo vn_h($rm); ?></div>
<?php endif; ?>
    <p><?php echo $haErro ? 'Há pelo menos um <strong>problema</strong> abaixo. Tire um print desta tela inteira e envie para quem cuida do sistema.' : 'Nenhum problema encontrado nas verificações abaixo.'; ?></p>
    <div>
        <form method="post"><button type="submit" name="acao" value="tabelas" class="cb-btn">Criar / conferir as tabelas agora</button></form>
        <form method="post"><button type="submit" name="acao" value="focus" class="cb-btn">Testar conexão com a Focus</button></form>
        <a class="cb-btn" href="notas-fiscais.php">Abrir Notas Fiscais</a>
    </div>
<?php
$grupoAtual = '';
foreach ($linhas as $l):
    if ($l[0] !== $grupoAtual) { $grupoAtual = $l[0]; echo '<h2>' . vn_h($grupoAtual) . '</h2>'; }
?>
    <div class="lin"><span class="sel <?php echo vn_h($l[2]); ?>"><?php echo vn_h($rotEst[$l[2]] ?? $l[2]); ?></span><span class="rot"><?php echo vn_h($l[1]); ?><?php if ($l[3] !== ''): ?><small><?php echo vn_h($l[3]); ?></small><?php endif; ?></span></div>
<?php endforeach; ?>
    <h2>Últimos erros gravados das notas</h2>
<?php if ($ultimos): ?>
    <pre><?php echo vn_h(implode("\n\n", $ultimos)); ?></pre>
<?php else: ?>
    <p>Nenhum erro das notas foi encontrado no arquivo de erros (ou o arquivo não está acessível por aqui).</p>
<?php endif; ?>
</div>
<?php vn_ui_shell_end($ativa); ?>
