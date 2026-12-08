<?php
/*
    VN System - Notas Fiscais (porta de entrada)

    Todo o conteúdo da tela está em _vn_nf_page.php. Esta porta existe para que QUALQUER problema
    (arquivo faltando, banco recusando um comando, erro de programação) apareça numa tela explicada,
    com o motivo, em vez de uma página em branco que o app mostra como "Página da Web não disponível".
    Também ajuda a achar a causa: a mensagem mostrada aqui é a do próprio servidor.
*/
$nfNivelOb = ob_get_level();
ob_start();

/* Tira caminhos do servidor do texto (a tela mostra o motivo, mas não a pasta da hospedagem). */
function nf_porta_limpa(string $t): string
{
    $raiz = array_filter([__DIR__, (string)($_SERVER['DOCUMENT_ROOT'] ?? '')], function ($x) { return $x !== ''; });
    $t = str_replace($raiz, '...', $t);
    $t = preg_replace('/\s+/', ' ', strip_tags($t));
    return function_exists('mb_substr') ? mb_substr($t, 0, 700) : substr($t, 0, 700);
}

function nf_porta_falha(string $mensagem, string $onde): void
{
    static $feito = false;
    if ($feito) {
        return;
    }
    $feito = true;
    global $nfNivelOb;
    while (ob_get_level() > (int)$nfNivelOb) {
        @ob_end_clean();
    }
    $msg = nf_porta_limpa($mensagem);
    @error_log('VN System [notas-fiscais] ' . $mensagem . ' @ ' . $onde);
    $ajax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    if (!headers_sent()) {
        http_response_code(200);   // 200 de propósito: o app só mostra o texto da tela quando a resposta é normal
        header('Content-Type: ' . ($ajax ? 'application/json' : 'text/html') . '; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    if ($ajax) {
        echo json_encode(['ok' => false, 'msg' => 'Erro no servidor: ' . $msg . ' (' . $onde . ')'], JSON_UNESCAPED_UNICODE);
        return;
    }
    $h = function ($x) { return htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8'); };
    ?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Notas Fiscais - erro</title>
<style>
:root { --bg:#f4f6f9; --card:#fff; --tx:#1b2430; --mut:#5d6b7c; --bd:#d9e0e8; --err:#b3261e; --errbg:#fdecea; --pri:#1f5eff; }
@media (prefers-color-scheme: dark) { :root { --bg:#10151c; --card:#18202a; --tx:#e8edf3; --mut:#9aa8b8; --bd:#2a3644; --err:#ff8a80; --errbg:#3a1d1b; --pri:#7aa2ff; } }
* { box-sizing:border-box; }
body { margin:0; background:var(--bg); color:var(--tx); font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
main { max-width:640px; margin:0 auto; padding:24px 16px 40px; }
.card { background:var(--card); border:1px solid var(--bd); border-radius:14px; padding:20px; }
h1 { font-size:1.2rem; margin:0 0 8px; }
p { margin:0 0 12px; color:var(--mut); }
.err { background:var(--errbg); color:var(--err); border-radius:10px; padding:12px 14px; font-size:.92rem; word-break:break-word; margin:0 0 14px; }
.onde { color:var(--mut); font-size:.8rem; margin:-6px 0 14px; word-break:break-all; }
.bt { display:inline-block; padding:11px 16px; margin:0 8px 8px 0; border-radius:10px; border:1px solid var(--bd); color:var(--tx); text-decoration:none; font-weight:600; }
.bt.pri { background:var(--pri); border-color:var(--pri); color:#fff; }
</style>
</head>
<body>
<main>
    <div class="card" role="alert">
        <h1>Não foi possível abrir as Notas Fiscais</h1>
        <p>O sistema encontrou um problema ao montar esta tela. Nenhuma nota foi emitida ou perdida por causa dele.</p>
        <div class="err"><?php echo $h($msg); ?></div>
        <div class="onde">Onde: <?php echo $h($onde); ?></div>
        <p>Tire um print desta tela e envie para quem cuida do sistema: a mensagem acima mostra o motivo exato.</p>
        <a class="bt pri" href="notas-diagnostico.php">Ver diagnóstico</a>
        <a class="bt" href="notas-fiscais.php">Tentar de novo</a>
        <a class="bt" href="inicial-vn.php">Voltar ao início</a>
    </div>
</main>
</body>
</html>
<?php
}

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        nf_porta_falha((string)$e['message'], basename((string)$e['file']) . ':' . (int)$e['line']);
    }
});

try {
    require __DIR__ . '/_vn_nf_page.php';
} catch (Throwable $nfErro) {
    nf_porta_falha($nfErro->getMessage(), basename($nfErro->getFile()) . ':' . $nfErro->getLine());
}
