<?php
/*
    VN System - Notas fiscais de serviço (NFS-e Nacional) pela Focus NFe.

    - Emite a nota da VN System pela API da Focus (token no banco, só o administrador vê; não vai no código nem no zip).
    - Todos os campos que a nota exige são conferidos AQUI no servidor (e também na tela): nada vai à Focus incompleto.
    - Cada nota gera uma "outra cobrança" (tabela própria vn_nf_cobrancas), separada de Cobranças/Mensalidades.
    - Ambiente de teste (homologação) é o padrão. Produção só quando alguém trocar de propósito em "Configuração".
    - A tela fica em notas-fiscais.php; o visual em assets/css/vn-notas.css e assets/js/vn-notas.js.

    Aviso: os nomes dos campos enviados à Focus (nf_payload) seguem a documentação da NFS-e Nacional da Focus.
    Se a prefeitura/Focus pedir algum campo a mais, ele entra em "Configuração > Avançado > campos extras" sem mexer no código.
*/
if (defined('VN_NF_LIB')) {
    return;
}
define('VN_NF_LIB', true);

const NF_EMITENTE_NOME = 'VN SYSTEM LTDA';
const NF_EMITENTE_CNPJ = '58181863000192';
const NF_EMITENTE_IBGE = '3547809';   // Santo André/SP

const NF_UFS = ['AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT', 'PA', 'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO'];

const NF_FORMAS = ['pix' => 'PIX', 'boleto' => 'Boleto', 'transferencia' => 'Transferência', 'dinheiro' => 'Dinheiro', 'cartao' => 'Cartão'];

// Código de tributação municipal (cTribMun) varia pela cidade onde o serviço foi feito, não só pelo
// serviço - confirmado com 2 notas reais da 11.02.01 em cidades diferentes (São Paulo = 001, São
// Caetano do Sul = 004). Essa tabela guarda as combinações serviço+cidade já confirmadas; fora daqui,
// usa o valor padrão cadastrado no serviço (bom pra 14.01.01, que só é feito em Santo André).
const NF_CTRIBMUN_POR_MUNICIPIO = [
    '110201|3550308' => '001', // São Paulo/SP (nota 84)
    '110201|3548807' => '004', // São Caetano do Sul/SP (nota 54)
];

function nf_tribmun_resolver(string $servicoCodigo, string $ibge, string $padraoServico): string
{
    $chave = $servicoCodigo . '|' . $ibge;
    return NF_CTRIBMUN_POR_MUNICIPIO[$chave] ?? $padraoServico;
}

/* ---------------------------------------------------------------- tabelas */
function nf_ensure_tables(): void
{
    static $feito = false;
    if ($feito) {
        return;
    }
    $feito = true;

    vn_exec("CREATE TABLE IF NOT EXISTS vn_nf_config (
        chave VARCHAR(60) NOT NULL PRIMARY KEY,
        valor TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Multi-empresa: cada empresa que emite nota pela nossa conta da Focus tem sua própria linha aqui.
    // Importante: na Focus, cada empresa cadastrada tem o SEU PRÓPRIO token (de homologação e de produção)
    // - não é um token só pra conta inteira. Por isso token_producao/token_homologacao ficam aqui, por
    // empresa, e não em vn_nf_config. A VN System é sempre a id=1 (semeada por nf_migrar_empresas a partir
    // do que já estava fixo/configurado), pra não quebrar nada que já funciona.
    vn_exec("CREATE TABLE IF NOT EXISTS vn_nf_empresas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nome VARCHAR(180) NOT NULL,
        cnpj VARCHAR(14) NOT NULL,
        telefone VARCHAR(30) NULL,
        email VARCHAR(160) NULL,
        cep VARCHAR(8) NULL,
        logradouro VARCHAR(190) NULL,
        numero VARCHAR(20) NULL,
        complemento VARCHAR(120) NULL,
        bairro VARCHAR(120) NULL,
        municipio_nome VARCHAR(120) NULL,
        uf CHAR(2) NULL,
        municipio_ibge VARCHAR(7) NOT NULL,
        inscricao_municipal VARCHAR(15) NULL,
        inscricao_estadual VARCHAR(20) NULL,
        nome_responsavel VARCHAR(180) NULL,
        cpf_responsavel VARCHAR(11) NULL,
        opcao_simples TINYINT NOT NULL DEFAULT 3,
        regime_sn TINYINT NOT NULL DEFAULT 1,
        regime_especial TINYINT NOT NULL DEFAULT 0,
        token_producao VARCHAR(80) NULL,
        token_homologacao VARCHAR(80) NULL,
        focus_empresa_id INT NULL,
        ativo TINYINT(1) NOT NULL DEFAULT 1,
        criado_em DATETIME NOT NULL,
        UNIQUE KEY uq_vn_nf_empresas_cnpj (cnpj)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    vn_exec("CREATE TABLE IF NOT EXISTS vn_nf_servicos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL DEFAULT 1,
        nome VARCHAR(120) NOT NULL,
        codigo VARCHAR(6) NOT NULL,
        nbs VARCHAR(9) NULL,
        cod_mun VARCHAR(3) NULL,
        ind_op VARCHAR(6) NULL,
        criado_em DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    vn_exec("CREATE TABLE IF NOT EXISTS vn_nf_notas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        empresa_id INT NOT NULL DEFAULT 1,
        ref VARCHAR(80) NOT NULL,
        ambiente VARCHAR(12) NOT NULL DEFAULT 'homologacao',
        status VARCHAR(20) NOT NULL DEFAULT 'enviando',
        cliente_id INT NULL,
        tomador_nome VARCHAR(180) NOT NULL,
        tomador_doc VARCHAR(14) NOT NULL,
        tomador_im VARCHAR(15) NULL,
        tomador_email VARCHAR(160) NOT NULL,
        tomador_telefone VARCHAR(30) NULL,
        tomador_cep VARCHAR(8) NOT NULL,
        tomador_logradouro VARCHAR(190) NOT NULL,
        tomador_numero VARCHAR(20) NOT NULL,
        tomador_complemento VARCHAR(120) NULL,
        tomador_bairro VARCHAR(120) NOT NULL,
        tomador_cidade VARCHAR(120) NOT NULL,
        tomador_uf CHAR(2) NOT NULL,
        tomador_ibge VARCHAR(7) NOT NULL,
        servico_id INT NULL,
        servico_nome VARCHAR(120) NOT NULL,
        servico_codigo VARCHAR(6) NOT NULL,
        servico_nbs VARCHAR(9) NULL,
        servico_cod_mun VARCHAR(3) NULL,
        servico_ind_op VARCHAR(6) NULL,
        valor DECIMAL(12,2) NOT NULL DEFAULT 0,
        competencia DATE NOT NULL,
        local_ibge VARCHAR(7) NOT NULL,
        iss_retido TINYINT(1) NOT NULL DEFAULT 0,
        numero_nfse VARCHAR(40) NULL,
        codigo_verificacao VARCHAR(80) NULL,
        criado_por VARCHAR(80) NULL,
        criado_em DATETIME NOT NULL,
        atualizado_em DATETIME NULL,
        cancelada_em DATETIME NULL,
        UNIQUE KEY uq_vn_nf_ref (ref),
        INDEX (status),
        INDEX (criado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    vn_exec("CREATE TABLE IF NOT EXISTS vn_nf_cobrancas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nota_id INT NOT NULL,
        cliente_id INT NULL,
        cliente_nome VARCHAR(180) NOT NULL,
        telefone VARCHAR(40) NULL,
        valor DECIMAL(12,2) NOT NULL DEFAULT 0,
        vencimento DATE NOT NULL,
        forma VARCHAR(20) NOT NULL DEFAULT 'pix',
        status VARCHAR(12) NOT NULL DEFAULT 'aberta',
        pago_em DATE NULL,
        pago_forma VARCHAR(20) NULL,
        observacao TEXT NULL,
        criado_em DATETIME NOT NULL,
        UNIQUE KEY uq_vn_nf_cob_nota (nota_id),
        INDEX (status),
        INDEX (vencimento)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Textos longos da nota (descrição, avisos, links, resposta da Focus) ficam em tabela própria:
    // assim a tabela principal cabe no limite de tamanho de linha do InnoDB mesmo em servidor com configuração antiga.
    vn_exec("CREATE TABLE IF NOT EXISTS vn_nf_textos (
        nota_id INT NOT NULL PRIMARY KEY,
        descricao TEXT NULL,
        mensagem TEXT NULL,
        link_pdf TEXT NULL,
        link_xml TEXT NULL,
        cancel_motivo TEXT NULL,
        resposta MEDIUMTEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    nf_migrar_legado();
    nf_migrar_nbs();
    nf_migrar_empresas();
    nf_semear_servicos();
}

/* Servidor que já tinha vn_nf_servicos/vn_nf_notas sem empresa_id: cria a coluna (com DEFAULT 1, que é
   a própria VN System) e semeia a linha 1 de vn_nf_empresas com os dados que já estavam fixos no código
   (NF_EMITENTE_*) ou configurados em "Configuração" - assim nada muda pra quem já usa o sistema. */
function nf_migrar_empresas(): void
{
    if (!vn_column_exists('vn_nf_servicos', 'empresa_id')) {
        vn_exec('ALTER TABLE vn_nf_servicos ADD COLUMN empresa_id INT NOT NULL DEFAULT 1 AFTER id');
    }
    if (!vn_column_exists('vn_nf_notas', 'empresa_id')) {
        vn_exec('ALTER TABLE vn_nf_notas ADD COLUMN empresa_id INT NOT NULL DEFAULT 1 AFTER id');
    }
    if (!vn_column_exists('vn_nf_empresas', 'token_producao')) {
        vn_exec('ALTER TABLE vn_nf_empresas ADD COLUMN token_producao VARCHAR(80) NULL AFTER regime_especial');
    }
    if (!vn_column_exists('vn_nf_empresas', 'token_homologacao')) {
        vn_exec('ALTER TABLE vn_nf_empresas ADD COLUMN token_homologacao VARCHAR(80) NULL AFTER token_producao');
    }
    if (vn_fetch_one('SELECT id FROM vn_nf_empresas WHERE id = 1')) {
        // Linha já existia (de uma migração anterior, antes de município/UF importarem pra tela de Nova
        // nota). Completa com Santo André/SP, que é onde a VN sempre esteve (NF_EMITENTE_IBGE).
        vn_exec("UPDATE vn_nf_empresas SET municipio_nome = 'Santo André', uf = 'SP' WHERE id = 1 AND (municipio_nome IS NULL OR municipio_nome = '')");
        return;
    }
    // Os tokens da VN já estavam salvos em vn_nf_config (conta tinha só uma empresa até aqui); migra pra
    // dentro da linha da empresa, que é onde token por empresa passa a morar a partir de agora.
    vn_exec(
        'INSERT INTO vn_nf_empresas (id, nome, cnpj, municipio_nome, uf, municipio_ibge, inscricao_municipal, opcao_simples, regime_sn, regime_especial, token_producao, token_homologacao, ativo, criado_em)
         VALUES (1, ?, ?, \'Santo André\', \'SP\', ?, ?, ?, ?, ?, ?, ?, 1, ?)',
        [
            NF_EMITENTE_NOME, NF_EMITENTE_CNPJ, nf_cfg('municipio_ibge', NF_EMITENTE_IBGE),
            nf_digits(nf_cfg('inscricao_municipal')) !== '' ? nf_digits(nf_cfg('inscricao_municipal')) : null,
            (int)nf_cfg('opcao_simples', '3'), (int)nf_cfg('regime_sn', '1'), (int)nf_cfg('regime_especial', '0'),
            trim(nf_cfg('token_producao')) !== '' ? trim(nf_cfg('token_producao')) : null,
            trim(nf_cfg('token_homologacao')) !== '' ? trim(nf_cfg('token_homologacao')) : null,
            date('Y-m-d H:i:s'),
        ]
    );
}

/* Servidor que já tinha as tabelas sem as colunas de Código NBS (cNBS), Código de Tributação Municipal
   (cTribMun) e Código Indicador de Operação (cIndOp): cria as colunas e, na primeira vez, já preenche o
   que já está confirmado por evidência real (2 notas reais da VN emitidas pelo outro sistema, nº84 em São
   Paulo e nº86 em Santo André): 14.01.01 (manutenção, feito em Santo André) = NBS 1.2001.60.00, código
   municipal 010, indicador de operação 050201. 11.02.01 (monitoramento, feito em São Paulo, segundo a
   contadora) = NBS 1.0106.19.00 (ela passou), código municipal 001 e indicador de operação 020201 (nº84).
   Se um dia esses serviços passarem a ser feitos num município diferente, esses 2 últimos códigos podem
   mudar: eles valem pro município onde o serviço normalmente é feito, não pro serviço em si. */
function nf_migrar_nbs(): void
{
    if (!vn_column_exists('vn_nf_servicos', 'nbs')) {
        vn_exec('ALTER TABLE vn_nf_servicos ADD COLUMN nbs VARCHAR(9) NULL AFTER codigo');
    }
    if (!vn_column_exists('vn_nf_servicos', 'cod_mun')) {
        vn_exec('ALTER TABLE vn_nf_servicos ADD COLUMN cod_mun VARCHAR(3) NULL AFTER nbs');
    }
    if (!vn_column_exists('vn_nf_servicos', 'ind_op')) {
        vn_exec('ALTER TABLE vn_nf_servicos ADD COLUMN ind_op VARCHAR(6) NULL AFTER cod_mun');
    }
    if (!vn_column_exists('vn_nf_notas', 'servico_nbs')) {
        vn_exec('ALTER TABLE vn_nf_notas ADD COLUMN servico_nbs VARCHAR(9) NULL AFTER servico_codigo');
    }
    if (!vn_column_exists('vn_nf_notas', 'servico_cod_mun')) {
        vn_exec('ALTER TABLE vn_nf_notas ADD COLUMN servico_cod_mun VARCHAR(3) NULL AFTER servico_nbs');
    }
    if (!vn_column_exists('vn_nf_notas', 'servico_ind_op')) {
        vn_exec('ALTER TABLE vn_nf_notas ADD COLUMN servico_ind_op VARCHAR(6) NULL AFTER servico_cod_mun');
    }
    if (!vn_column_exists('vn_nf_notas', 'tomador_im')) {
        vn_exec('ALTER TABLE vn_nf_notas ADD COLUMN tomador_im VARCHAR(15) NULL AFTER tomador_doc');
    }
    if (nf_cfg('nbs_preenchido_contadora') === '') {
        vn_exec("UPDATE vn_nf_servicos SET nbs = '120016000' WHERE codigo = '140101' AND (nbs IS NULL OR nbs = '')");
        vn_exec("UPDATE vn_nf_servicos SET nbs = '101061900' WHERE codigo = '110201' AND (nbs IS NULL OR nbs = '')");
        nf_cfg_set('nbs_preenchido_contadora', date('Y-m-d H:i:s'));
    }
    if (nf_cfg('cod_mun_preenchido_nota86') === '') {
        vn_exec("UPDATE vn_nf_servicos SET cod_mun = '010' WHERE codigo = '140101' AND (cod_mun IS NULL OR cod_mun = '')");
        nf_cfg_set('cod_mun_preenchido_nota86', date('Y-m-d H:i:s'));
    }
    if (nf_cfg('ibscbs_preenchido_notas84_86') === '') {
        vn_exec("UPDATE vn_nf_servicos SET cod_mun = '001' WHERE codigo = '110201' AND (cod_mun IS NULL OR cod_mun = '')");
        vn_exec("UPDATE vn_nf_servicos SET ind_op = '050201' WHERE codigo = '140101' AND (ind_op IS NULL OR ind_op = '')");
        vn_exec("UPDATE vn_nf_servicos SET ind_op = '020201' WHERE codigo = '110201' AND (ind_op IS NULL OR ind_op = '')");
        nf_cfg_set('ibscbs_preenchido_notas84_86', date('Y-m-d H:i:s'));
    }
}

/* Serviços da VN System tirados dos documentos da empresa (comprovante de CNPJ, CADESP e contrato social):
   atividades de SERVIÇO do CNAE principal e secundários. As demais atividades (comércio) não emitem nota de serviço.
   O código de tributação nacional é SUGESTÃO: o contador confirma antes de emitir em produção. */
const NF_SERVICOS_VN = [
    ['Instalação e manutenção elétrica', '070201'],                       // CNAE 43.21-5/00
    ['Monitoramento de sistemas de segurança eletrônico', '110201'],      // CNAE 80.20-0/01
];

/* Cadastra os serviços acima uma única vez (na primeira abertura). Se a lista já tinha serviços, não mexe nela.
   Apagar um serviço depois não faz ele voltar. */
function nf_semear_servicos(): void
{
    if (nf_cfg('servicos_semeados') !== '') {
        return;
    }
    $jaTem = (int)(vn_fetch_one('SELECT COUNT(*) c FROM vn_nf_servicos')['c'] ?? 0) > 0;
    if (!$jaTem) {
        foreach (NF_SERVICOS_VN as $s) {
            vn_exec('INSERT INTO vn_nf_servicos (nome, codigo, criado_em) VALUES (?, ?, ?)', [$s[0], $s[1], date('Y-m-d H:i:s')]);
        }
    }
    nf_cfg_set('servicos_conferidos', $jaTem ? '1' : '0');
    nf_cfg_set('servicos_semeados', date('Y-m-d H:i:s'));
}

const NF_COLS_TEXTO = ['descricao', 'mensagem', 'link_pdf', 'link_xml', 'cancel_motivo', 'resposta'];

/* Servidor que já criou a tabela no formato antigo (textos dentro de vn_nf_notas): passa tudo para vn_nf_textos. */
function nf_migrar_legado(): void
{
    if (!vn_column_exists('vn_nf_notas', 'descricao')) {
        return;
    }
    $cols = [];
    foreach (NF_COLS_TEXTO as $c) {
        $cols[] = vn_column_exists('vn_nf_notas', $c) ? "`$c`" : 'NULL';
    }
    vn_exec('INSERT IGNORE INTO vn_nf_textos (nota_id, ' . implode(', ', array_map(function ($c) { return "`$c`"; }, NF_COLS_TEXTO)) . ') SELECT id, ' . implode(', ', $cols) . ' FROM vn_nf_notas');
    foreach (NF_COLS_TEXTO as $c) {
        if (vn_column_exists('vn_nf_notas', $c)) {
            vn_exec("ALTER TABLE vn_nf_notas DROP COLUMN `$c`");
        }
    }
}

/* Grava um ou mais textos longos da nota (cria a linha se ainda não existe). */
function nf_textos_set(int $id, array $campos): void
{
    $cols = ['nota_id'];
    $ph = ['?'];
    $vals = [$id];
    $upd = [];
    foreach ($campos as $c => $v) {
        if (!in_array($c, NF_COLS_TEXTO, true)) {
            continue;
        }
        $cols[] = "`$c`";
        $ph[] = '?';
        $vals[] = $v;
        $upd[] = "`$c` = VALUES(`$c`)";
    }
    if (count($cols) === 1) {
        return;
    }
    vn_exec('INSERT INTO vn_nf_textos (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $ph) . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $upd), $vals);
}

/* Parte dos campos que vai para vn_nf_notas e parte que vai para vn_nf_textos; atualiza as duas. */
function nf_nota_atualizar(int $id, array $campos): void
{
    $texto = [];
    $sets = [];
    $vals = [];
    foreach ($campos as $c => $v) {
        if (in_array($c, NF_COLS_TEXTO, true)) {
            $texto[$c] = $v;
            continue;
        }
        $sets[] = "`$c` = ?";
        $vals[] = $v;
    }
    if ($sets) {
        $vals[] = $id;
        vn_exec('UPDATE vn_nf_notas SET ' . implode(', ', $sets) . ' WHERE id = ?', $vals);
    }
    nf_textos_set($id, $texto);
}

/* ------------------------------------------------------------ configuração */
function nf_cfg_all(bool $recarregar = false): array
{
    static $cache = null;
    if ($cache === null || $recarregar) {
        $cache = [];
        foreach (vn_fetch_all('SELECT chave, valor FROM vn_nf_config') as $r) {
            $cache[(string)$r['chave']] = (string)$r['valor'];
        }
    }
    return $cache;
}

function nf_cfg(string $chave, string $padrao = ''): string
{
    $todas = nf_cfg_all();
    return array_key_exists($chave, $todas) && $todas[$chave] !== '' ? $todas[$chave] : $padrao;
}

function nf_cfg_set(string $chave, string $valor): void
{
    vn_exec('REPLACE INTO vn_nf_config (chave, valor) VALUES (?, ?)', [$chave, $valor]);
    nf_cfg_all(true);
}

/* --------------------------------------------------------------- multi-empresa */
function nf_empresas(bool $somenteAtivas = true): array
{
    $sql = 'SELECT * FROM vn_nf_empresas';
    if ($somenteAtivas) {
        $sql .= ' WHERE ativo = 1';
    }
    $sql .= ' ORDER BY id ASC';
    return vn_fetch_all($sql);
}

function nf_empresa_por_id(int $id): ?array
{
    $e = vn_fetch_one('SELECT * FROM vn_nf_empresas WHERE id = ?', [$id]);
    return $e ?: null;
}

/* Empresa escolhida nesta sessão (seletor na tela de Configuração). Sem escolha ainda, ou escolha
   inválida/desativada, cai pra empresa de menor id (a VN System, sempre id=1) - assim quem nunca mexeu
   no seletor continua vendo exatamente o que sempre viu. */
function nf_empresa_ativa(): array
{
    $id = (int)($_SESSION['nf_empresa_id'] ?? 0);
    if ($id > 0) {
        $e = nf_empresa_por_id($id);
        if ($e && (int)$e['ativo'] === 1) {
            return $e;
        }
    }
    $todas = nf_empresas();
    if ($todas) {
        return $todas[0];
    }
    return [
        'id' => 1, 'nome' => NF_EMITENTE_NOME, 'cnpj' => NF_EMITENTE_CNPJ, 'municipio_ibge' => NF_EMITENTE_IBGE,
        'municipio_nome' => 'Santo André', 'uf' => 'SP',
        'inscricao_municipal' => null, 'opcao_simples' => 3, 'regime_sn' => 1, 'regime_especial' => 0,
        'token_producao' => '', 'token_homologacao' => '',
    ];
}

function nf_empresa_selecionar(int $id): bool
{
    $e = nf_empresa_por_id($id);
    if (!$e || (int)$e['ativo'] !== 1) {
        return false;
    }
    $_SESSION['nf_empresa_id'] = $id;
    return true;
}

function nf_ambiente(): string
{
    return nf_cfg('ambiente', 'homologacao') === 'producao' ? 'producao' : 'homologacao';
}

/* Cada empresa cadastrada na Focus tem o SEU PRÓPRIO token (a Focus não tem um token único pra conta toda).
   Sem $empresaId, usa a empresa selecionada na sessão (tela de Configuração). */
function nf_token(?int $empresaId = null): string
{
    $emp = $empresaId !== null ? (nf_empresa_por_id($empresaId) ?? nf_empresa_ativa()) : nf_empresa_ativa();
    return trim((string)($emp[nf_ambiente() === 'producao' ? 'token_producao' : 'token_homologacao'] ?? ''));
}

/* "••••9X2Z": o token nunca volta inteiro para a tela. */
function nf_token_mascara(string $t): string
{
    $t = trim($t);
    if ($t === '') {
        return '';
    }
    return '••••' . substr($t, -4);
}

function nf_base_url(): string
{
    if (defined('VN_FOCUS_BASE_URL') && VN_FOCUS_BASE_URL) {
        return rtrim((string)VN_FOCUS_BASE_URL, '/');
    }
    $o = trim(nf_cfg('focus_base_url'));
    if ($o !== '') {
        return rtrim($o, '/');
    }
    return nf_ambiente() === 'producao' ? 'https://api.focusnfe.com.br' : 'https://homologacao.focusnfe.com.br';
}

/* O que ainda falta para poder emitir (lista de frases; vazia = pronto). Sem $empresaId, usa a empresa da sessão. */
function nf_pendencias(?int $empresaId = null): array
{
    $p = [];
    if (nf_token($empresaId) === '') {
        $p[] = 'Falta o token da Focus NFe do ambiente ' . (nf_ambiente() === 'producao' ? 'de produção' : 'de teste') . '.';
    }
    if (!nf_servicos($empresaId)) {
        $p[] = 'Cadastre ao menos um serviço (nome e código de tributação nacional, que o contador informa).';
    } elseif (nf_ambiente() === 'producao' && nf_cfg('servicos_conferidos') === '0') {
        $p[] = 'Confirme com o contador os códigos dos serviços cadastrados e clique em "Já confirmei" em Configuração.';
    }
    return $p;
}

/* Pendências de TODAS as empresas ativas, juntas numa lista só - a empresa agora é escolhida nota a nota
   (não tem mais "empresa da vez" pras telas gerais), então o aviso precisa cobrir todas elas de uma vez. */
function nf_pendencias_todas(): array
{
    $todas = nf_empresas();
    $multi = count($todas) > 1;
    $lista = [];
    foreach ($todas as $e) {
        foreach (nf_pendencias((int)$e['id']) as $msg) {
            $lista[] = $multi ? ($e['nome'] . ': ' . $msg) : $msg;
        }
    }
    return $lista;
}

function nf_servicos(?int $empresaId = null): array
{
    $empresaId = $empresaId ?? (int)nf_empresa_ativa()['id'];
    return vn_fetch_all('SELECT id, nome, codigo, nbs, cod_mun, ind_op FROM vn_nf_servicos WHERE empresa_id = ? ORDER BY nome ASC', [$empresaId]);
}

/* -------------------------------------------------------------- validações */
function nf_digits($v): string
{
    return preg_replace('/\D+/', '', (string)$v);
}

/* 11 números viram 000.000.000-00; 14 viram 00.000.000/0000-00; outro tamanho fica como veio. */
function nf_doc_fmt($d): string
{
    $d = nf_digits($d);
    if (strlen($d) === 11) {
        return substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9);
    }
    if (strlen($d) === 14) {
        return substr($d, 0, 2) . '.' . substr($d, 2, 3) . '.' . substr($d, 5, 3) . '/' . substr($d, 8, 4) . '-' . substr($d, 12);
    }
    return $d;
}

function nf_cpf_valido(string $cpf): bool
{
    $cpf = nf_digits($cpf);
    if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
        return false;
    }
    for ($t = 9; $t < 11; $t++) {
        $soma = 0;
        for ($i = 0; $i < $t; $i++) {
            $soma += (int)$cpf[$i] * (($t + 1) - $i);
        }
        $dv = ((10 * $soma) % 11) % 10;
        if ((int)$cpf[$t] !== $dv) {
            return false;
        }
    }
    return true;
}

function nf_cnpj_valido(string $cnpj): bool
{
    $cnpj = nf_digits($cnpj);
    if (strlen($cnpj) !== 14 || preg_match('/^(\d)\1{13}$/', $cnpj)) {
        return false;
    }
    $pesos = [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]];
    foreach ($pesos as $n => $pp) {
        $soma = 0;
        foreach ($pp as $i => $peso) {
            $soma += (int)$cnpj[$i] * $peso;
        }
        $resto = $soma % 11;
        $dv = $resto < 2 ? 0 : 11 - $resto;
        if ((int)$cnpj[12 + $n] !== $dv) {
            return false;
        }
    }
    return true;
}

function nf_data_valida(string $d): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
        return false;
    }
    return (int)$m[1] >= 2000 && (int)$m[1] <= 2100 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

function nf_txt($v, int $max = 255): string
{
    $v = trim(preg_replace('/\s+/', ' ', (string)$v));
    return mb_substr($v, 0, $max);
}

/*
    Confere o formulário de nova nota. Devolve ['dados' => [...], 'erros' => [campo => mensagem]].
    Nada é "perdoado": todo campo obrigatório vazio ou inválido entra em 'erros' (a tela mostra todos de uma vez).
*/
function nf_validar(array $p): array
{
    $e = [];
    $d = [];
    $hoje = date('Y-m-d');

    // Empresa: agora é escolhida na hora de emitir (não mais "a empresa da sessão"), então os serviços
    // e a checagem de retenção de ISS seguem a empresa escolhida AQUI, no formulário.
    $d['empresa_id'] = (int)($p['empresa_id'] ?? 0);
    $emp = nf_empresa_por_id($d['empresa_id']);
    if (!$emp || (int)$emp['ativo'] !== 1) {
        $e['empresa_id'] = 'Escolha a empresa que está emitindo a nota.';
        $emp = null;
    }
    $servicos = $emp ? nf_servicos($d['empresa_id']) : [];

    $d['cliente_id'] = (int)($p['cliente_id'] ?? 0);
    $d['form_ref'] = strtolower(preg_replace('/[^a-z0-9]/i', '', (string)($p['form_ref'] ?? '')));
    if (strlen($d['form_ref']) < 10 || strlen($d['form_ref']) > 60) {
        $e['form_ref'] = 'A página ficou desatualizada. Abra "Emitir nota" de novo.';
    }

    // Cliente (tomador)
    $d['tomador_nome'] = nf_txt($p['tomador_nome'] ?? '', 180);
    if (mb_strlen($d['tomador_nome']) < 3) {
        $e['tomador_nome'] = 'Informe o nome ou a razão social do cliente.';
    }

    $d['tomador_doc'] = nf_digits($p['tomador_doc'] ?? '');
    if ($d['tomador_doc'] === '') {
        $e['tomador_doc'] = 'Informe o CPF ou o CNPJ do cliente.';
    } elseif (strlen($d['tomador_doc']) === 11) {
        if (!nf_cpf_valido($d['tomador_doc'])) {
            $e['tomador_doc'] = 'Este CPF não é válido. Confira os números.';
        }
    } elseif (strlen($d['tomador_doc']) === 14) {
        if (!nf_cnpj_valido($d['tomador_doc'])) {
            $e['tomador_doc'] = 'Este CNPJ não é válido. Confira os números.';
        }
    } else {
        $e['tomador_doc'] = 'CPF tem 11 números e CNPJ tem 14.';
    }

    $d['tomador_im'] = nf_digits($p['tomador_im'] ?? '');
    if (strlen($d['tomador_im']) > 15) {
        $d['tomador_im'] = substr($d['tomador_im'], 0, 15);
    }

    $d['tomador_email'] = nf_txt($p['tomador_email'] ?? '', 160);
    if ($d['tomador_email'] === '') {
        $e['tomador_email'] = 'Informe o e-mail do cliente (a nota é enviada para ele).';
    } elseif (!filter_var($d['tomador_email'], FILTER_VALIDATE_EMAIL)) {
        $e['tomador_email'] = 'Este e-mail não parece válido.';
    }

    $d['tomador_telefone'] = nf_txt($p['tomador_telefone'] ?? '', 30);
    $tel = nf_digits($d['tomador_telefone']);
    if ($tel !== '' && (strlen($tel) < 10 || strlen($tel) > 13)) {
        $e['tomador_telefone'] = 'Telefone com DDD, por exemplo (11) 91234-5678.';
    }

    $d['tomador_cep'] = nf_digits($p['tomador_cep'] ?? '');
    if (strlen($d['tomador_cep']) !== 8) {
        $e['tomador_cep'] = 'Informe o CEP com 8 números.';
    }
    $d['tomador_logradouro'] = nf_txt($p['tomador_logradouro'] ?? '', 190);
    if ($d['tomador_logradouro'] === '') {
        $e['tomador_logradouro'] = 'Informe a rua ou avenida.';
    }
    $d['tomador_numero'] = nf_txt($p['tomador_numero'] ?? '', 20);
    if ($d['tomador_numero'] === '') {
        $e['tomador_numero'] = 'Informe o número (ou S/N).';
    }
    $d['tomador_complemento'] = nf_txt($p['tomador_complemento'] ?? '', 120);
    $d['tomador_bairro'] = nf_txt($p['tomador_bairro'] ?? '', 120);
    if ($d['tomador_bairro'] === '') {
        $e['tomador_bairro'] = 'Informe o bairro.';
    }
    $d['tomador_cidade'] = nf_txt($p['tomador_cidade'] ?? '', 120);
    if ($d['tomador_cidade'] === '') {
        $e['tomador_cidade'] = 'Informe a cidade.';
    }
    $d['tomador_uf'] = strtoupper(nf_txt($p['tomador_uf'] ?? '', 2));
    if (!in_array($d['tomador_uf'], NF_UFS, true)) {
        $e['tomador_uf'] = 'Escolha o estado (UF).';
    }
    $d['tomador_ibge'] = nf_digits($p['tomador_ibge'] ?? '');
    if (strlen($d['tomador_ibge']) !== 7) {
        $e['tomador_ibge'] = 'Falta o código IBGE da cidade (7 números). Preencher o CEP já traz esse código.';
    }

    // Serviço
    $d['servico_id'] = (int)($p['servico_id'] ?? 0);
    $serv = null;
    foreach ($servicos as $s) {
        if ((int)$s['id'] === $d['servico_id']) {
            $serv = $s;
            break;
        }
    }
    if (!$serv) {
        $e['servico_id'] = 'Escolha o serviço prestado.';
        $d['servico_nome'] = '';
        $d['servico_codigo'] = '';
        $d['servico_nbs'] = '';
        $d['servico_cod_mun'] = '';
        $d['servico_ind_op'] = '';
    } else {
        $d['servico_nome'] = (string)$serv['nome'];
        $d['servico_codigo'] = (string)$serv['codigo'];
        $d['servico_nbs'] = (string)($serv['nbs'] ?? '');
        $d['servico_cod_mun'] = (string)($serv['cod_mun'] ?? '');
        $d['servico_ind_op'] = (string)($serv['ind_op'] ?? '');
    }

    $d['descricao'] = trim(preg_replace("/[ \t]+/", ' ', str_replace(["\r\n", "\r"], "\n", (string)($p['descricao'] ?? ''))));
    $tam = mb_strlen($d['descricao']);
    if ($tam < 15) {
        $e['descricao'] = 'Descreva o serviço (mínimo 15 letras) para constar na nota.';
    } elseif ($tam > 2000) {
        $e['descricao'] = 'A descrição passou de 2000 letras. Resuma um pouco.';
    }

    $valor = vn_money_db($p['valor'] ?? '0');
    $d['valor'] = round((float)$valor, 2);
    if ($d['valor'] <= 0) {
        $e['valor'] = 'Informe o valor do serviço (maior que zero).';
    } elseif ($d['valor'] > 99999999.99) {
        $e['valor'] = 'Valor alto demais. Confira.';
    }

    $d['competencia'] = trim((string)($p['competencia'] ?? ''));
    if (!nf_data_valida($d['competencia'])) {
        $e['competencia'] = 'Informe a data em que o serviço foi prestado.';
    } elseif ($d['competencia'] > $hoje) {
        $e['competencia'] = 'A data do serviço não pode ser no futuro.';
    }

    $d['local_ibge'] = nf_digits($p['local_ibge'] ?? '');
    if (strlen($d['local_ibge']) !== 7) {
        $e['local_ibge'] = 'Informe o código IBGE do município onde o serviço foi feito (7 números).';
    } elseif ($serv) {
        $d['servico_cod_mun'] = nf_tribmun_resolver($d['servico_codigo'], $d['local_ibge'], $d['servico_cod_mun']);
    }

    $ret = (string)($p['iss_retido'] ?? '');
    if ($ret !== '0' && $ret !== '1') {
        $e['iss_retido'] = 'Diga se o ISS fica retido pelo cliente.';
        $d['iss_retido'] = 0;
    } else {
        $d['iss_retido'] = (int)$ret;
        // Confirmado pela Focus (erro "tpRetISSQN"): Santo André não tem regra de retenção do ISSQN
        // parametrizada, então retido só é permitido quando o serviço é feito fora da cidade da empresa.
        if ($d['iss_retido'] === 1 && $emp && $d['local_ibge'] === $emp['municipio_ibge']) {
            $e['iss_retido'] = 'Esse município não tem regra de retenção de ISS. "Retido" só vale pra serviço feito fora da cidade da empresa.';
        }
    }

    // Cobrança
    $d['cob_vencimento'] = trim((string)($p['cob_vencimento'] ?? ''));
    if (!nf_data_valida($d['cob_vencimento'])) {
        $e['cob_vencimento'] = 'Informe o vencimento da cobrança.';
    }
    $d['cob_forma'] = (string)($p['cob_forma'] ?? '');
    if (!isset(NF_FORMAS[$d['cob_forma']])) {
        $e['cob_forma'] = 'Escolha como o cliente vai pagar.';
    }
    $d['cob_obs'] = nf_txt($p['cob_obs'] ?? '', 500);

    return ['dados' => $d, 'erros' => $e];
}

/* -------------------------------------------------------------- Focus NFe */
/* Chama a API. Devolve ['http' => código, 'json' => array|null, 'raw' => texto, 'erro' => problema de rede/config ou '']. */
function nf_http(string $metodo, string $caminho, ?array $corpo = null, ?int $empresaId = null): array
{
    $token = nf_token($empresaId);
    if ($token === '') {
        return ['http' => 0, 'json' => null, 'raw' => '', 'erro' => 'Falta o token da Focus NFe em Configuração.'];
    }
    if (!function_exists('curl_init')) {
        return ['http' => 0, 'json' => null, 'raw' => '', 'erro' => 'O servidor não tem a extensão cURL ligada (peça à hospedagem).'];
    }
    $ch = curl_init(nf_base_url() . $caminho);
    $cab = ['Accept: application/json'];
    $op = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($metodo),
        CURLOPT_USERPWD => $token . ':',
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($corpo !== null) {
        $op[CURLOPT_POSTFIELDS] = json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cab[] = 'Content-Type: application/json';
    }
    $op[CURLOPT_HTTPHEADER] = $cab;
    curl_setopt_array($ch, $op);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['http' => 0, 'json' => null, 'raw' => '', 'erro' => 'Não consegui falar com a Focus agora' . ($err !== '' ? ' (' . $err . ')' : '') . '.'];
    }
    $json = json_decode((string)$raw, true);
    return ['http' => $http, 'json' => is_array($json) ? $json : null, 'raw' => (string)$raw, 'erro' => ''];
}

/* Texto de erro da Focus em português simples. */
function nf_erro_texto(array $r): string
{
    if ($r['erro'] !== '') {
        return $r['erro'];
    }
    $j = $r['json'] ?? null;
    $partes = [];
    if (is_array($j)) {
        $cod = (string)($j['codigo'] ?? '');
        $msg = trim((string)($j['mensagem'] ?? ''));
        if ($cod === 'permissao_negada') {
            return 'A Focus recusou o token (' . ($msg !== '' ? $msg : 'permissão negada') . '). Confira o token em Configuração.';
        }
        if ($msg !== '') {
            $partes[] = $msg;
        }
        foreach ((array)($j['erros'] ?? []) as $x) {
            if (is_array($x)) {
                $t = trim((string)($x['mensagem'] ?? ''));
                $c = trim((string)($x['correcao'] ?? ''));
                if ($t !== '') {
                    $partes[] = $t . ($c !== '' ? ' (' . $c . ')' : '');
                }
            } elseif (is_string($x) && trim($x) !== '') {
                $partes[] = trim($x);
            }
        }
        foreach ((array)($j['erros_nfse'] ?? $j['erros_autorizacao'] ?? []) as $x) {
            if (is_array($x)) {
                $t = trim((string)($x['mensagem'] ?? $x['descricao'] ?? ''));
                if ($t !== '') {
                    $partes[] = $t;
                }
            }
        }
    }
    if (!$partes) {
        $partes[] = 'A Focus respondeu com erro ' . (int)$r['http'] . '.';
    }
    return mb_substr(implode(' · ', array_unique($partes)), 0, 1500);
}

/* ------------------------------------------------ API de Empresas (conta na Focus, não a nota em si) */
/* Dá pra consultar/trocar coisas do cadastro da empresa na Focus (ex.: série do RPS da NFSe Nacional), pra
   evitar que a numeração colida com outro sistema que a VN já usa. Essa API é sempre no servidor de PRODUÇÃO
   da Focus e usa o token de PRODUÇÃO DA PRÓPRIA EMPRESA (cada empresa tem o seu), mesmo que o app esteja
   configurado em ambiente de homologação — é a própria Focus quem decide assim (não tem servidor de
   empresas separado por ambiente). $tokenForcado é só pra ações que ainda não têm token de empresa (ex.:
   cadastrar uma empresa nova usando o Token Master da conta). */
function nf_empresa_http(string $metodo, string $caminho, ?array $corpo = null, ?string $tokenForcado = null): array
{
    $token = $tokenForcado !== null ? trim($tokenForcado) : trim((string)(nf_empresa_ativa()['token_producao'] ?? ''));
    if ($token === '') {
        return ['http' => 0, 'json' => null, 'erro' => 'Falta o token de PRODUÇÃO da Focus desta empresa em Configuração (precisa dele mesmo só pra consultar/ajustar a numeração).'];
    }
    if (!function_exists('curl_init')) {
        return ['http' => 0, 'json' => null, 'erro' => 'O servidor não tem a extensão cURL ligada (peça à hospedagem).'];
    }
    $ch = curl_init('https://api.focusnfe.com.br/v2' . $caminho);
    $cab = ['Accept: application/json'];
    $op = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($metodo),
        CURLOPT_USERPWD => $token . ':',
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($corpo !== null) {
        $op[CURLOPT_POSTFIELDS] = json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cab[] = 'Content-Type: application/json';
    }
    $op[CURLOPT_HTTPHEADER] = $cab;
    curl_setopt_array($ch, $op);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['http' => 0, 'json' => null, 'erro' => 'Não consegui falar com a Focus agora' . ($err !== '' ? ' (' . $err . ')' : '') . '.'];
    }
    $json = json_decode((string)$raw, true);
    return ['http' => $http, 'json' => $json, 'erro' => ''];
}

/* Acha o cadastro da empresa ativa na Focus pelo CNPJ (a API de Empresas identifica pelo "id" interno dela,
   não pelo CNPJ). Sem $cnpj informado, usa o CNPJ da empresa selecionada no momento. */
function nf_empresa_achar(?string $cnpj = null): array
{
    $cnpj = $cnpj !== null ? nf_digits($cnpj) : nf_digits((string)nf_empresa_ativa()['cnpj']);
    $r = nf_empresa_http('GET', '/empresas?cnpj=' . $cnpj);
    if ($r['erro'] !== '') {
        return ['ok' => false, 'msg' => $r['erro']];
    }
    if ($r['http'] === 401) {
        return ['ok' => false, 'msg' => 'A Focus recusou o token de produção (não autorizado). Confira o token em Configuração.'];
    }
    if ($r['http'] !== 200 || !is_array($r['json'])) {
        return ['ok' => false, 'msg' => 'A Focus respondeu algo inesperado (HTTP ' . (int)$r['http'] . ').'];
    }
    foreach ($r['json'] as $emp) {
        if (is_array($emp) && nf_digits((string)($emp['cnpj'] ?? '')) === $cnpj) {
            return ['ok' => true, 'empresa' => $emp];
        }
    }
    return ['ok' => false, 'msg' => 'Não encontrei essa empresa (CNPJ ' . $cnpj . ') cadastrada nessa conta da Focus.'];
}

/* Cadastra uma empresa NOVA na Focus (POST /v2/empresas). Usa o Token Master da conta - é o único momento em
   que ele entra em jogo, porque a empresa ainda não tem o próprio token. Em caso de sucesso, a Focus devolve
   o id interno dela e os tokens de homologação/produção já gerados para essa empresa. */
function nf_empresa_criar_focus(array $dados, string $tokenMaster): array
{
    $corpo = array_filter([
        'nome' => $dados['nome'],
        'cnpj' => $dados['cnpj'],
        'municipio' => $dados['municipio_nome'],
        'uf' => $dados['uf'],
        'inscricao_estadual' => $dados['inscricao_estadual'] !== '' ? $dados['inscricao_estadual'] : null,
        'inscricao_municipal' => $dados['inscricao_municipal'] !== '' ? $dados['inscricao_municipal'] : null,
        'cep' => $dados['cep'] !== '' ? $dados['cep'] : null,
        'logradouro' => $dados['logradouro'] !== '' ? $dados['logradouro'] : null,
        'numero' => $dados['numero'] !== '' ? $dados['numero'] : null,
        'complemento' => $dados['complemento'] !== '' ? $dados['complemento'] : null,
        'bairro' => $dados['bairro'] !== '' ? $dados['bairro'] : null,
        'telefone' => $dados['telefone'] !== '' ? $dados['telefone'] : null,
        'email' => $dados['email'] !== '' ? $dados['email'] : null,
        'nome_responsavel' => $dados['nome_responsavel'] !== '' ? $dados['nome_responsavel'] : null,
        'cpf_responsavel' => $dados['cpf_responsavel'] !== '' ? $dados['cpf_responsavel'] : null,
        'regime_tributario' => $dados['regime_tributario'],
    ], static fn($v) => $v !== null);
    $corpo['habilita_nfsen_producao'] = true;
    $corpo['habilita_nfsen_homologacao'] = true;
    $corpo['habilita_nfse'] = false; // a Focus não deixa habilitar junto com habilita_nfsen_producao
    if ($dados['certificado_base64'] !== '') {
        $corpo['arquivo_certificado_base64'] = $dados['certificado_base64'];
        $corpo['senha_certificado'] = $dados['certificado_senha'];
    }
    $r = nf_empresa_http('POST', '/empresas', $corpo, $tokenMaster);
    if ($r['erro'] !== '') {
        return ['ok' => false, 'msg' => $r['erro']];
    }
    if ($r['http'] === 401) {
        return ['ok' => false, 'msg' => 'A Focus recusou o Token Master (não autorizado). Confira em Configuração → Empresa.'];
    }
    if ($r['http'] >= 200 && $r['http'] < 300 && is_array($r['json'])) {
        return ['ok' => true, 'focus' => $r['json']];
    }
    $msg = 'A Focus recusou o cadastro (HTTP ' . (int)$r['http'] . ').';
    if (is_array($r['json'])) {
        if (!empty($r['json']['erros']) && is_array($r['json']['erros'])) {
            $partes = [];
            foreach ($r['json']['erros'] as $er) {
                $partes[] = trim((string)($er['campo'] ?? '') . ': ' . (string)($er['mensagem'] ?? ''), ': ');
            }
            if ($partes) {
                $msg .= ' ' . implode(' · ', $partes);
            }
        } elseif (!empty($r['json']['mensagem'])) {
            $msg .= ' ' . (string)$r['json']['mensagem'];
        }
    }
    return ['ok' => false, 'msg' => $msg];
}

/* Só consulta a série/próximo número atuais (não muda nada). */
function nf_empresa_consultar_serie(): array
{
    $e = nf_empresa_achar();
    if (!$e['ok']) {
        return $e;
    }
    $emp = $e['empresa'];
    return [
        'ok' => true,
        'id' => (int)($emp['id'] ?? 0),
        'serie_producao' => $emp['serie_nfsen_producao'] ?? '',
        'proximo_producao' => $emp['proximo_numero_nfsen_producao'] ?? '',
        'serie_homologacao' => $emp['serie_nfsen_homologacao'] ?? '',
        'proximo_homologacao' => $emp['proximo_numero_nfsen_homologacao'] ?? '',
    ];
}

/* Troca a série do RPS da NFSe Nacional em PRODUÇÃO, pra não colidir com outro sistema que a VN já usa pra emitir
   (ex.: trocar de "1" pra "2"). Só mexe em produção: homologação é só teste, não tem risco de colisão de verdade. */
function nf_empresa_definir_serie(string $serieNova): array
{
    $serieNova = trim($serieNova);
    if ($serieNova === '' || !ctype_digit($serieNova) || strlen($serieNova) > 5) {
        return ['ok' => false, 'msg' => 'A série tem que ser um número (ex.: 2).'];
    }
    $e = nf_empresa_achar();
    if (!$e['ok']) {
        return $e;
    }
    $id = (int)($e['empresa']['id'] ?? 0);
    if ($id <= 0) {
        return ['ok' => false, 'msg' => 'A Focus não devolveu o identificador da empresa.'];
    }
    $r = nf_empresa_http('PUT', '/empresas/' . $id, ['serie_nfsen_producao' => $serieNova]);
    if ($r['erro'] !== '') {
        return ['ok' => false, 'msg' => $r['erro']];
    }
    if ($r['http'] >= 200 && $r['http'] < 300) {
        return ['ok' => true, 'msg' => 'Série da NFSe Nacional em produção trocada para ' . $serieNova . '. Isso não muda nada em homologação nem afeta as notas já emitidas.'];
    }
    $msg = is_array($r['json']) ? trim((string)($r['json']['mensagem'] ?? '')) : '';
    return ['ok' => false, 'msg' => 'A Focus recusou (HTTP ' . (int)$r['http'] . ')' . ($msg !== '' ? ': ' . $msg : '.')];
}

function nf_status_focus(string $s): string
{
    $s = strtolower(trim($s));
    if (in_array($s, ['autorizado', 'autorizada', 'concluido', 'sucesso'], true)) {
        return 'autorizada';
    }
    if (in_array($s, ['cancelado', 'cancelada'], true)) {
        return 'cancelada';
    }
    if (in_array($s, ['erro_autorizacao', 'rejeitado', 'rejeitada', 'negado', 'erro'], true)) {
        return 'erro';
    }
    if ($s === 'erro_cancelamento') {
        return 'autorizada';
    }
    return 'processando';
}

/* Primeiro valor preenchido entre várias chaves possíveis (olha na raiz e um nível abaixo). */
function nf_pegar(array $j, array $chaves): string
{
    foreach ($chaves as $c) {
        if (isset($j[$c]) && !is_array($j[$c]) && trim((string)$j[$c]) !== '') {
            return trim((string)$j[$c]);
        }
    }
    foreach ($j as $sub) {
        if (is_array($sub)) {
            foreach ($chaves as $c) {
                if (isset($sub[$c]) && !is_array($sub[$c]) && trim((string)$sub[$c]) !== '') {
                    return trim((string)$sub[$c]);
                }
            }
        }
    }
    return '';
}

function nf_url_abs(string $u): string
{
    $u = trim($u);
    if ($u === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $u)) {
        return $u;
    }
    return nf_base_url() . '/' . ltrim($u, '/');
}

/* Monta o JSON enviado à Focus (NFS-e Nacional). */
function nf_payload(array $n): array
{
    $emp = nf_empresa_por_id((int)($n['empresa_id'] ?? 1)) ?? nf_empresa_ativa();
    $doc = (string)$n['tomador_doc'];
    $p = [
        // -2min de folga: erro oficial E0008 (dhEmi não pode ser posterior ao processamento no
        // Sistema Nacional) acontece quando o relógio do nosso servidor está um pouco à frente do
        // relógio da Focus/ADN no instante exato do envio.
        'data_emissao' => (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->modify('-2 minutes')->format('Y-m-d\TH:i:sP'),
        'data_competencia' => (string)$n['competencia'],
        'codigo_municipio_emissora' => (int)$emp['municipio_ibge'],
        'cnpj_prestador' => (string)$emp['cnpj'],
        'codigo_opcao_simples_nacional' => (int)$emp['opcao_simples'],
        // Regra da contadora: o normal é recolher o ISS pelo Simples/DAS (regime 1, o de Configuração).
        // Mas quando o cliente retém o ISS na nota (fora do município), a Focus precisa calcular o valor
        // retido de verdade - então essa nota específica tem que ir no regime 2 (ISS pela NFS-e), senão o
        // ISSQN Apurado fica em branco e não dá pra saber quanto foi retido.
        'regime_tributario_simples_nacional' => ((int)($n['iss_retido'] ?? 0) === 1) ? 2 : (int)$emp['regime_sn'],
        'regime_especial_tributacao' => (int)$emp['regime_especial'],
    ];
    // Só manda a Inscrição Municipal do prestador se a empresa tiver uma cadastrada.
    // Santo André recusa a nota se vier IM sem ter "informações complementares" cadastradas
    // no CNC da NFS-e nacional para a empresa: "IM do prestador não deve ser informado...".
    $imPrest = nf_digits((string)($emp['inscricao_municipal'] ?? ''));
    if ($imPrest !== '') {
        $p['inscricao_municipal_prestador'] = $imPrest;
    }
    if (strlen($doc) === 14) {
        $p['cnpj_tomador'] = $doc;
    } else {
        $p['cpf_tomador'] = $doc;
    }
    $imTomador = nf_digits((string)($n['tomador_im'] ?? ''));
    if ($imTomador !== '') {
        $p['inscricao_municipal_tomador'] = $imTomador;
    }
    $p['razao_social_tomador'] = (string)$n['tomador_nome'];
    $p['codigo_municipio_tomador'] = (int)$n['tomador_ibge'];
    $p['cep_tomador'] = (string)$n['tomador_cep'];
    $p['logradouro_tomador'] = (string)$n['tomador_logradouro'];
    $p['numero_tomador'] = (string)$n['tomador_numero'];
    if ((string)($n['tomador_complemento'] ?? '') !== '') {
        $p['complemento_tomador'] = (string)$n['tomador_complemento'];
    }
    $p['bairro_tomador'] = (string)$n['tomador_bairro'];
    if (nf_digits($n['tomador_telefone'] ?? '') !== '') {
        $p['telefone_tomador'] = nf_digits($n['tomador_telefone']);
    }
    $p['email_tomador'] = (string)$n['tomador_email'];
    // Reforma tributária (NT 009): o leiaute nacional passou a exigir o indicador do destinatário (indDest).
    // 0 = o tomador da nota é também quem recebe o serviço. Sem isso a Focus recusa o XML ("expected is indDest").
    $p['indicador_destinatario'] = 0;
    // O grupo de tributos da DPS exige informar os totais de tributos. Para quem NÃO é optante pelo Simples Nacional,
    // dá para usar o indicador "não informar" (0). Mas para ME/EPP e MEI (optantes), a Focus recusa esse indicador:
    // "Para ME/EPP o indicador de informação de valor total de tributos não pode ser informado." Nesse caso manda os
    // percentuais zerados (Federais/Estaduais/Municipais), igual a uma NFS-e real já emitida pela VN System em
    // produção por outro emissor (nº 86, mesmo CNPJ): lá aparece "Federais: 0,00%; Estaduais: 0,00%; Municipais: 0,00%".
    if ((string)$emp['opcao_simples'] === '1') {
        $p['indicador_total_tributacao'] = 0;
    } else {
        $p['percentual_total_tributos_federais'] = 0;
        $p['percentual_total_tributos_estaduais'] = 0;
        $p['percentual_total_tributos_municipais'] = 0;
    }
    $p['codigo_municipio_prestacao'] = (int)$n['local_ibge'];
    $p['codigo_tributacao_nacional_iss'] = (string)$n['servico_codigo'];
    // Código NBS (cNBS) e Código de Tributação Municipal (cTribMun): opcionais pra Focus, mas confirmados
    // numa nota real da VN (nº86) e usados pela Prefeitura de Santo André pra calcular o ISSQN/IBS/CBS de
    // verdade (sem eles a nota passa, mas sai com os valores de tributo em branco).
    $nbs = (string)($n['servico_nbs'] ?? '');
    if ($nbs !== '') {
        $p['codigo_nbs'] = $nbs;
    }
    $codMun = (string)($n['servico_cod_mun'] ?? '');
    if ($codMun !== '') {
        $p['codigo_tributacao_municipal_iss'] = $codMun;
    }
    // Reforma tributária (IBS/CBS): CST (situação tributária) e cClassTrib (classificação tributária) são
    // obrigatórios pra Focus. "000"/"000001" = tributação integral, regra geral (sem regime especial) -
    // confirmado em 2 notas reais da VN emitidas pelo outro sistema (nº84 e nº86), igual nos dois.
    $p['ibs_cbs_situacao_tributaria'] = '000';
    $p['ibs_cbs_classificacao_tributaria'] = '000001';
    // Código indicador de operação (cIndOp): opcional, mas varia pelo município onde o serviço é feito
    // (confirmado: Santo André = 050201, São Paulo = 020201). Só manda quando já sabemos o certo.
    $indOp = (string)($n['servico_ind_op'] ?? '');
    if ($indOp !== '') {
        $p['codigo_indicador_operacao'] = $indOp;
    }
    $p['descricao_servico'] = (string)$n['descricao'];
    $p['valor_servico'] = round((float)$n['valor'], 2);
    $p['tributacao_iss'] = 1;
    $p['tipo_retencao_iss'] = ((int)$n['iss_retido'] === 1) ? 2 : 1;

    // Campos extras (Configuração > Avançado): um JSON simples {"campo": valor} que entra por cima.
    $extra = json_decode(nf_cfg('payload_extra'), true);
    if (is_array($extra)) {
        foreach ($extra as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z0-9_]{2,60}$/i', $k)) {
                $p[$k] = $v;
            }
        }
    }
    return $p;
}

/* Exclui da lista uma nota RECUSADA (status erro) junto com a cobrança dela. Nota autorizada, cancelada ou em andamento
   nunca é apagada (são documentos fiscais). Devolve ['ok' => bool, 'msg' => texto]. */
function nf_excluir_erro(int $id): array
{
    $n = vn_fetch_one('SELECT id, status, tomador_nome FROM vn_nf_notas WHERE id = ?', [$id]);
    if (!$n) {
        return ['ok' => false, 'msg' => 'Nota não encontrada (talvez já tenha sido excluída).'];
    }
    if ($n['status'] !== 'erro') {
        return ['ok' => false, 'msg' => 'Só dá para excluir nota recusada. Nota emitida ou cancelada fica guardada como documento fiscal.'];
    }
    $cob = vn_fetch_one('SELECT status FROM vn_nf_cobrancas WHERE nota_id = ?', [$id]);
    if ($cob && $cob['status'] === 'paga') {
        return ['ok' => false, 'msg' => 'A cobrança desta nota está marcada como paga. Desfaça o pagamento antes de excluir.'];
    }
    vn_exec('DELETE FROM vn_nf_cobrancas WHERE nota_id = ?', [$id]);
    vn_exec('DELETE FROM vn_nf_textos WHERE nota_id = ?', [$id]);
    vn_exec("DELETE FROM vn_nf_notas WHERE id = ? AND status = 'erro'", [$id]);
    return ['ok' => true, 'msg' => 'Nota recusada excluída.'];
}

/* Exclui todas as notas recusadas. Devolve quantas saíram e quantas ficaram (cobrança paga). */
/* Sem $empresaId, apaga as recusadas de TODAS as empresas (o botão sempre age sobre o que está na lista
   na hora: se a lista estiver filtrada por empresa, só essa é passada aqui). */
function nf_excluir_erros(?int $empresaId = null): array
{
    $ok = 0;
    $ficou = 0;
    $sql = "SELECT id FROM vn_nf_notas WHERE status = 'erro'";
    $pr = [];
    if ($empresaId !== null) {
        $sql .= ' AND empresa_id = ?';
        $pr[] = $empresaId;
    }
    foreach (vn_fetch_all($sql, $pr) as $r) {
        if (nf_excluir_erro((int)$r['id'])['ok']) {
            $ok++;
        } else {
            $ficou++;
        }
    }
    return ['excluidas' => $ok, 'ficaram' => $ficou];
}

function nf_nota(int $id): ?array
{
    return vn_fetch_one(
        'SELECT n.*, t.descricao, t.mensagem, t.link_pdf, t.link_xml, t.cancel_motivo FROM vn_nf_notas n LEFT JOIN vn_nf_textos t ON t.nota_id = n.id WHERE n.id = ?',
        [$id]
    );
}

/* Guarda na nota o que a Focus respondeu (status, número, links, mensagem) e acerta a cobrança junto. */
function nf_aplicar_resposta(int $id, array $r, string $statusPadrao = 'processando'): string
{
    $j = $r['json'] ?? [];
    $st = nf_status_focus((string)($j['status'] ?? ''));
    if (!isset($j['status'])) {
        $st = $statusPadrao;
    }
    $campos = ['atualizado_em' => date('Y-m-d H:i:s'), 'resposta' => mb_substr($r['raw'], 0, 60000)];
    $num = nf_pegar($j, ['numero_nfse', 'numero']);
    if ($num !== '') {
        $campos['numero_nfse'] = mb_substr($num, 0, 40);
    }
    $cv = nf_pegar($j, ['codigo_verificacao', 'codigo_verificacao_nfse']);
    if ($cv !== '') {
        $campos['codigo_verificacao'] = mb_substr($cv, 0, 80);
    }
    $pdf = nf_url_abs(nf_pegar($j, ['url_danfse', 'caminho_danfse', 'url_pdf', 'url']));
    if ($pdf !== '') {
        $campos['link_pdf'] = mb_substr($pdf, 0, 600);
    }
    $xml = nf_url_abs(nf_pegar($j, ['caminho_xml_nota_fiscal', 'url_xml', 'caminho_xml']));
    if ($xml !== '') {
        $campos['link_xml'] = mb_substr($xml, 0, 600);
    }
    if ($st === 'erro') {
        $campos['mensagem'] = nf_erro_texto($r['http'] >= 200 && $r['http'] < 300 ? ['erro' => '', 'json' => $j, 'http' => $r['http']] : $r);
        if (nf_pegar($j, ['mensagem_sefaz', 'mensagem']) !== '' && $campos['mensagem'] === 'A Focus respondeu com erro ' . (int)$r['http'] . '.') {
            $campos['mensagem'] = nf_pegar($j, ['mensagem_sefaz', 'mensagem']);
        }
    } elseif ($st === 'autorizada') {
        $campos['mensagem'] = null;
    }
    $campos['status'] = $st;
    if ($st === 'cancelada') {
        $campos['cancelada_em'] = date('Y-m-d H:i:s');
    }
    nf_nota_atualizar($id, $campos);
    nf_acertar_cobranca($id, $st);
    return $st;
}

/* Nota com erro ou cancelada: a cobrança dela deixa de valer (some dos totais). */
function nf_acertar_cobranca(int $notaId, string $statusNota): void
{
    if ($statusNota === 'erro' || $statusNota === 'cancelada') {
        vn_exec("UPDATE vn_nf_cobrancas SET status = 'cancelada' WHERE nota_id = ? AND status = 'aberta'", [$notaId]);
    }
}

/*
    Cria a nota (e a cobrança dela) e manda para a Focus. Devolve ['ok' => bool, 'id' => int, 'msg' => texto].
    A referência do formulário (form_ref) é única: apertar duas vezes não emite duas notas.
*/
function nf_emitir(array $d, string $usuario): array
{
    $empresaId = (int)$d['empresa_id'];
    $pend = nf_pendencias($empresaId);
    if ($pend) {
        return ['ok' => false, 'id' => 0, 'msg' => implode(' ', $pend)];
    }
    $ref = 'vn' . $d['form_ref'];
    if (vn_fetch_one('SELECT id FROM vn_nf_notas WHERE ref = ?', [$ref])) {
        return ['ok' => false, 'id' => 0, 'msg' => 'Esta nota já foi enviada. Veja na lista.'];
    }
    $agora = date('Y-m-d H:i:s');
    vn_exec(
        'INSERT INTO vn_nf_notas (empresa_id, ref, ambiente, status, cliente_id, tomador_nome, tomador_doc, tomador_im, tomador_email, tomador_telefone, tomador_cep, tomador_logradouro, tomador_numero, tomador_complemento, tomador_bairro, tomador_cidade, tomador_uf, tomador_ibge, servico_id, servico_nome, servico_codigo, servico_nbs, servico_cod_mun, servico_ind_op, valor, competencia, local_ibge, iss_retido, criado_por, criado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $empresaId, $ref, nf_ambiente(), 'enviando', $d['cliente_id'] > 0 ? $d['cliente_id'] : null, $d['tomador_nome'], $d['tomador_doc'], $d['tomador_im'] !== '' ? $d['tomador_im'] : null, $d['tomador_email'],
            $d['tomador_telefone'], $d['tomador_cep'], $d['tomador_logradouro'], $d['tomador_numero'], $d['tomador_complemento'], $d['tomador_bairro'],
            $d['tomador_cidade'], $d['tomador_uf'], $d['tomador_ibge'], $d['servico_id'], $d['servico_nome'], $d['servico_codigo'], $d['servico_nbs'], $d['servico_cod_mun'], $d['servico_ind_op'],
            $d['valor'], $d['competencia'], $d['local_ibge'], $d['iss_retido'], mb_substr($usuario, 0, 80), $agora,
        ]
    );
    $id = vn_last_id();
    nf_textos_set($id, ['descricao' => $d['descricao']]);
    vn_exec(
        'INSERT INTO vn_nf_cobrancas (nota_id, cliente_id, cliente_nome, telefone, valor, vencimento, forma, status, observacao, criado_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $d['cliente_id'] > 0 ? $d['cliente_id'] : null, $d['tomador_nome'], $d['tomador_telefone'], $d['valor'], $d['cob_vencimento'], $d['cob_forma'], 'aberta', $d['cob_obs'] !== '' ? $d['cob_obs'] : null, $agora]
    );

    $nota = nf_nota($id);
    $r = nf_http('POST', '/v2/nfsen?ref=' . rawurlencode($ref), nf_payload($nota), (int)$nota['empresa_id']);
    if ($r['erro'] !== '') {
        // Sem resposta: pode ou não ter chegado. Fica "enviando" até alguém clicar em Atualizar.
        nf_nota_atualizar($id, ['mensagem' => $r['erro'] . ' Clique em Atualizar para conferir se a nota foi criada.', 'atualizado_em' => $agora]);
        return ['ok' => false, 'id' => $id, 'msg' => $r['erro'] . ' A nota ficou na lista como "Enviando": use Atualizar para conferir.'];
    }
    if ($r['http'] >= 200 && $r['http'] < 300) {
        $st = nf_aplicar_resposta($id, $r, 'processando');
        if ($st === 'erro') {
            return ['ok' => false, 'id' => $id, 'msg' => 'A nota foi recusada: ' . (nf_nota($id)['mensagem'] ?? '')];
        }
        return ['ok' => true, 'id' => $id, 'msg' => $st === 'autorizada' ? 'Nota emitida.' : 'Nota enviada. A prefeitura está processando, atualiza sozinho.'];
    }
    // Recusada na hora (campo faltando, token errado...): a nota e a cobrança ficam marcadas como erro.
    $msg = nf_erro_texto($r);
    nf_nota_atualizar($id, ['status' => 'erro', 'mensagem' => $msg, 'resposta' => mb_substr($r['raw'], 0, 60000), 'atualizado_em' => $agora]);
    nf_acertar_cobranca($id, 'erro');
    return ['ok' => false, 'id' => $id, 'msg' => 'A Focus não aceitou a nota: ' . $msg];
}

/* Pergunta à Focus como está a nota e atualiza aqui. Devolve o status novo. */
function nf_sincronizar(int $id): array
{
    $n = nf_nota($id);
    if (!$n) {
        return ['ok' => false, 'status' => '', 'msg' => 'Nota não encontrada.'];
    }
    if (in_array($n['status'], ['autorizada', 'cancelada', 'erro'], true) && $n['status'] !== 'autorizada') {
        return ['ok' => true, 'status' => $n['status'], 'msg' => ''];
    }
    $r = nf_http('GET', '/v2/nfsen/' . rawurlencode((string)$n['ref']), null, (int)$n['empresa_id']);
    if ($r['erro'] !== '') {
        return ['ok' => false, 'status' => $n['status'], 'msg' => $r['erro']];
    }
    if ($r['http'] === 404) {
        if ($n['status'] === 'enviando') {
            nf_nota_atualizar($id, ['status' => 'erro', 'mensagem' => 'A nota não chegou à Focus. Emita de novo.', 'atualizado_em' => date('Y-m-d H:i:s')]);
            nf_acertar_cobranca($id, 'erro');
            return ['ok' => true, 'status' => 'erro', 'msg' => 'A nota não chegou à Focus.'];
        }
        return ['ok' => false, 'status' => $n['status'], 'msg' => 'A Focus ainda não encontrou esta nota.'];
    }
    if ($r['http'] >= 200 && $r['http'] < 300) {
        $st = nf_aplicar_resposta($id, $r, 'processando');
        return ['ok' => true, 'status' => $st, 'msg' => ''];
    }
    return ['ok' => false, 'status' => $n['status'], 'msg' => nf_erro_texto($r)];
}

/* Cancela uma nota autorizada (motivo de 15 a 255 letras). */
function nf_cancelar(int $id, string $motivo): array
{
    $n = nf_nota($id);
    if (!$n || $n['status'] !== 'autorizada') {
        return ['ok' => false, 'msg' => 'Só dá para cancelar nota autorizada.'];
    }
    $motivo = nf_txt($motivo, 255);
    if (mb_strlen($motivo) < 15) {
        return ['ok' => false, 'msg' => 'Explique o motivo do cancelamento (mínimo 15 letras).'];
    }
    $cob = vn_fetch_one("SELECT status FROM vn_nf_cobrancas WHERE nota_id = ?", [$id]);
    if ($cob && $cob['status'] === 'paga') {
        return ['ok' => false, 'msg' => 'A cobrança desta nota já foi marcada como paga. Desfaça o pagamento antes de cancelar a nota.'];
    }
    $r = nf_http('DELETE', '/v2/nfsen/' . rawurlencode((string)$n['ref']), ['justificativa' => $motivo], (int)$n['empresa_id']);
    if ($r['erro'] !== '') {
        return ['ok' => false, 'msg' => $r['erro']];
    }
    if ($r['http'] < 200 || $r['http'] >= 300) {
        return ['ok' => false, 'msg' => 'A Focus não cancelou: ' . nf_erro_texto($r)];
    }
    nf_textos_set($id, ['cancel_motivo' => $motivo]);
    $j = $r['json'] ?? [];
    $st = nf_status_focus((string)($j['status'] ?? 'cancelado'));
    if ($st === 'cancelada' || !isset($j['status'])) {
        nf_nota_atualizar($id, ['status' => 'cancelada', 'cancelada_em' => date('Y-m-d H:i:s'), 'atualizado_em' => date('Y-m-d H:i:s'), 'resposta' => mb_substr($r['raw'], 0, 60000)]);
        nf_acertar_cobranca($id, 'cancelada');
        return ['ok' => true, 'msg' => 'Nota cancelada. A cobrança dela também foi cancelada.'];
    }
    return ['ok' => true, 'msg' => 'Pedido de cancelamento enviado. Clique em Atualizar para ver o resultado.'];
}

/* Baixa o PDF ou o XML da nota pelo servidor (o app instalado não abre link de fora direto). */
function nf_baixar(array $n, string $tipo): void
{
    $url = $tipo === 'xml' ? (string)$n['link_xml'] : (string)$n['link_pdf'];
    if ($url === '' || !preg_match('#^https?://([^/:]+)#i', $url, $m)) {
        http_response_code(404);
        echo 'Arquivo ainda não disponível.';
        exit;
    }
    // Só baixa de endereços da Focus, do portal nacional da NFS-e ou do endereço da API configurado:
    // evita usar esta tela para buscar qualquer site. O token só é enviado ao endereço da própria API.
    $host = strtolower($m[1]);
    $hostApi = strtolower((string)parse_url(nf_base_url(), PHP_URL_HOST));
    $dominiosOk = ['focusnfe.com.br', 'nfse.gov.br'];
    $permitido = ($host === $hostApi);
    foreach ($dominiosOk as $dom) {
        if ($host === $dom || substr($host, -strlen('.' . $dom)) === '.' . $dom) {
            $permitido = true;
        }
    }
    if (!$permitido && preg_match('/^focus[a-z0-9-]*\.(s3[a-z0-9.-]*\.)?amazonaws\.com$/', $host)) {
        $permitido = true;   // armazenamento de arquivos da Focus
    }
    if (!$permitido) {
        http_response_code(403);
        echo 'Endereço não permitido.';
        exit;
    }
    if (!function_exists('curl_init')) {
        http_response_code(500);
        echo 'O servidor não tem a extensão cURL ligada (peça à hospedagem).';
        exit;
    }
    $ch = curl_init($url);
    $op = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 12, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_UNRESTRICTED_AUTH => false];
    if ($host === $hostApi && nf_token() !== '') {
        $op[CURLOPT_USERPWD] = nf_token() . ':';
        $op[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
    }
    curl_setopt_array($ch, $op);
    $corpo = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($corpo === false || $http < 200 || $http >= 300) {
        http_response_code(502);
        echo 'Não consegui baixar o arquivo agora.';
        exit;
    }
    $num = preg_replace('/[^0-9A-Za-z_-]+/', '', (string)($n['numero_nfse'] ?? '')) ?: ('ref-' . (int)$n['id']);
    $ext = $tipo === 'xml' ? 'xml' : 'pdf';
    header('Content-Type: ' . ($tipo === 'xml' ? 'application/xml' : 'application/pdf'));
    header('Content-Disposition: attachment; filename="nfse-' . $num . '.' . $ext . '"');
    header('Content-Length: ' . strlen($corpo));
    header('X-Content-Type-Options: nosniff');
    echo $corpo;
    exit;
}

/* ---------------------------------------------------------- outras cobranças */
function nf_cob_estado(array $c, string $hoje): string
{
    if ($c['status'] === 'paga') {
        return 'paga';
    }
    if ($c['status'] === 'cancelada') {
        return 'cancelada';
    }
    return ($c['vencimento'] ?? '') < $hoje ? 'atrasada' : 'aberta';
}

/* Primeiro dia do mês ('2026-12') e do mês seguinte. Filtro do mês por faixa de datas: comparar DATE_FORMAT(...) com texto
   dá erro "Illegal mix of collations" em servidor cuja conexão usa outra ordenação de texto que o banco. */
function nf_faixa_mes(string $mes): array
{
    $ini = preg_match('/^\d{4}-\d{2}$/', $mes) ? $mes . '-01' : date('Y-m-01');
    return [$ini, date('Y-m-d', strtotime($ini . ' +1 month'))];
}

/* Sem $empresaId, soma as cobranças de TODAS as empresas juntas (a empresa agora é só um filtro opcional
   nas telas gerais, não é mais "a empresa da vez"). */
function nf_cob_resumo(string $hoje, string $mesAtual, ?int $empresaId = null): array
{
    [$mesIni, $mesFim] = nf_faixa_mes($mesAtual);
    $w = $empresaId !== null ? 'WHERE n.empresa_id = ?' : '';
    $pr = [$hoje, $hoje, $mesIni, $mesFim, $mesIni, $mesFim];
    if ($empresaId !== null) {
        $pr[] = $empresaId;
    }
    $r = vn_fetch_one(
        "SELECT
            COALESCE(SUM(CASE WHEN c.status = 'aberta' THEN c.valor END), 0) AS aberto,
            COALESCE(SUM(CASE WHEN c.status = 'aberta' AND c.vencimento < ? THEN c.valor END), 0) AS atrasado,
            COALESCE(SUM(CASE WHEN c.status = 'aberta' AND c.vencimento < ? THEN 1 END), 0) AS qtd_atrasada,
            COALESCE(SUM(CASE WHEN c.status = 'aberta' THEN 1 END), 0) AS qtd_aberta,
            COALESCE(SUM(CASE WHEN c.status = 'paga' AND c.pago_em >= ? AND c.pago_em < ? THEN c.valor END), 0) AS recebido_mes,
            COALESCE(SUM(CASE WHEN c.status = 'paga' AND c.pago_em >= ? AND c.pago_em < ? THEN 1 END), 0) AS qtd_recebida
         FROM vn_nf_cobrancas c JOIN vn_nf_notas n ON n.id = c.nota_id $w",
        $pr
    );
    return $r ?: ['aberto' => 0, 'atrasado' => 0, 'qtd_atrasada' => 0, 'qtd_aberta' => 0, 'recebido_mes' => 0, 'qtd_recebida' => 0];
}

/* Clientes cadastrados (com CNPJ e endereço quando houver) para preencher a nota. Colunas variam: usa só as que existem. */
function nf_clientes(): array
{
    if (!vn_table_exists('clientes')) {
        return [];
    }
    $idCol = vn_first_col('clientes', ['id', 'cliente_id', 'id_cliente']);
    if (!$idCol) {
        return [];
    }
    $nomeCol = vn_first_col('clientes', ['nome', 'nome_cliente', 'razao_social', 'razao_cliente', 'fantasia', 'fantasia_cliente', 'cliente']);
    $docCol = vn_first_col('clientes', ['cnpj', 'cnpj_cliente', 'documento', 'cpf_cnpj']);
    $mailCol = vn_first_col('clientes', ['email', 'email_cliente', 'cliente_email']);
    $telCol = vn_first_col('clientes', ['telefone', 'telefone_cliente', 'celular', 'celular_cliente', 'fone']);
    $imCol = vn_first_col('clientes', ['inscricao_municipal', 'inscricao_municipal_cliente', 'insc_municipal', 'im']);
    $sel = ["`$idCol` AS id", ($nomeCol ? "`$nomeCol`" : "CONCAT('Cliente #', `$idCol`)") . ' AS nome', ($docCol ? "`$docCol`" : "''") . ' AS doc', ($mailCol ? "`$mailCol`" : "''") . ' AS email', ($telCol ? "`$telCol`" : "''") . ' AS tel', ($imCol ? "`$imCol`" : "''") . ' AS im'];
    $rows = vn_fetch_all('SELECT ' . implode(', ', $sel) . ' FROM clientes ORDER BY nome ASC LIMIT 1500');

    $end = [];
    if (vn_table_exists('enderecos_clientes')) {
        $t = 'enderecos_clientes';
        $cc = vn_first_col($t, ['cliente_id', 'id_cliente']);
        if ($cc) {
            // Os nomes das colunas variam de uma instalação para outra (mesma lista usada em clientes-admin.php).
            $mapa = [
                'logradouro'  => ['logradouro', 'logradouro_cliente', 'endereco', 'endereco_cliente', 'rua', 'rua_cliente'],
                'numero'      => ['numero', 'numero_cliente'],
                'complemento' => ['complemento', 'complemento_cliente'],
                'bairro'      => ['bairro', 'bairro_cliente'],
                'cidade'      => ['cidade', 'cidade_cliente'],
                'uf'          => ['uf', 'uf_cliente', 'estado'],
                'cep'         => ['cep', 'cep_cliente'],
            ];
            $sel = ["`$cc` AS cid"];
            foreach ($mapa as $campo => $nomes) {
                $col = vn_first_col($t, $nomes);
                $sel[] = ($col ? "`$col`" : "''") . ' AS ' . $campo;
            }
            $ordem = vn_column_exists($t, 'principal') ? "`principal` DESC, " : '';
            $ordem .= vn_column_exists($t, 'id') ? "`id` ASC" : "`$cc` ASC";
            foreach (vn_fetch_all('SELECT ' . implode(', ', $sel) . " FROM `$t` ORDER BY $ordem LIMIT 4000") as $e) {
                if (!isset($end[(int)$e['cid']]) && trim((string)$e['logradouro']) !== '') {
                    $end[(int)$e['cid']] = $e;
                }
            }
        }
    }
    // A inscrição municipal pode não existir como coluna no cadastro geral de clientes. Nesse caso,
    // puxa da última nota já emitida pra esse CPF/CNPJ (quem digitou uma vez não precisa digitar de novo).
    $imHist = [];
    if (vn_column_exists('vn_nf_notas', 'tomador_im')) {
        foreach (vn_fetch_all("SELECT tomador_doc, tomador_im FROM vn_nf_notas WHERE tomador_im IS NOT NULL AND tomador_im <> '' ORDER BY criado_em DESC") as $h) {
            $docHist = (string)$h['tomador_doc'];
            if (!isset($imHist[$docHist])) {
                $imHist[$docHist] = (string)$h['tomador_im'];
            }
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $e = $end[(int)$r['id']] ?? [];
        $doc = nf_digits($r['doc']);
        $im = trim((string)($r['im'] ?? ''));
        if ($im === '' && isset($imHist[$doc])) {
            $im = $imHist[$doc];
        }
        $out[] = [
            'id' => (int)$r['id'],
            'nome' => trim((string)$r['nome']),
            'doc' => $doc,
            'im' => $im,
            'email' => trim((string)$r['email']),
            'tel' => trim((string)$r['tel']),
            'cep' => nf_digits($e['cep'] ?? ''),
            'logradouro' => trim((string)($e['logradouro'] ?? '')),
            'numero' => trim((string)($e['numero'] ?? '')),
            'complemento' => trim((string)($e['complemento'] ?? '')),
            'bairro' => trim((string)($e['bairro'] ?? '')),
            'cidade' => trim((string)($e['cidade'] ?? '')),
            'uf' => strtoupper(trim((string)($e['uf'] ?? ''))),
        ];
    }
    return $out;
}

function nf_status_rotulo(string $s): array
{
    switch ($s) {
        case 'autorizada': return ['Autorizada', 'ok'];
        case 'processando': return ['Processando', 'info'];
        case 'enviando': return ['Enviando', 'info'];
        case 'erro': return ['Recusada', 'bad'];
        case 'cancelada': return ['Cancelada', 'mute'];
    }
    return [ucfirst($s), 'mute'];
}
