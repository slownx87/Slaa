/* =========================================================================
   VN System — Notas Fiscais (notas-fiscais.php)
   - Janelas (detalhe, cancelar, pagar) e atualização automática de notas "em processamento".
   - Formulário de nova nota: máscaras, preenchimento pelo cliente cadastrado e pelo CEP, conferência de TODOS os campos
     obrigatórios (as mesmas regras do servidor), resumo ao lado, janela "Conferir antes de emitir" e envio sem recarregar.
   O servidor confere tudo de novo: esta tela só avisa antes, para não perder tempo.
   ========================================================================= */
(function (w, d) {
  'use strict';

  var VN = w.VN = w.VN || {};
  function aviso(msg, tipo) { if (VN.toast) VN.toast(msg, tipo || ''); }
  function $(sel, raiz) { return (raiz || d).querySelector(sel); }
  function $$(sel, raiz) { return Array.prototype.slice.call((raiz || d).querySelectorAll(sel)); }
  function digitos(v) { return String(v == null ? '' : v).replace(/\D+/g, ''); }

  var raiz = d.getElementById('nfRoot');
  if (!raiz) return;

  /* ---------------------------------------------------------------- janelas */
  function abrir(dlg) {
    $$('dialog[open]').forEach(function (o) { if (o !== dlg) o.close(); });
    if (dlg && !dlg.open) { if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', ''); }
  }
  d.addEventListener('click', function (e) {
    var alvo = e.target;
    if (!alvo || !alvo.closest) return;
    var bt = alvo.closest('[data-nf-abrir]');
    if (bt) { abrir(d.getElementById(bt.getAttribute('data-nf-abrir'))); return; }
    if (alvo.closest('[data-nf-fechar]')) { var dl = alvo.closest('dialog'); if (dl) dl.close(); return; }
    if (alvo.tagName === 'DIALOG' && alvo.classList.contains('cb-sheet')) {
      var r = alvo.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) alvo.close();
    }
  });

  /* envio duplo: desliga o botão ao enviar qualquer formulário daqui (menos o de nova nota, que tem fluxo próprio) */
  $$('form', raiz).forEach(function (f) {
    if (f.id === 'nfForm') return;
    f.addEventListener('submit', function (e) {
      if (e.defaultPrevented) return;
      setTimeout(function () {
        if (e.defaultPrevented) return;
        $$('button[type="submit"]', f).forEach(function (b) { b.setAttribute('aria-busy', 'true'); b.disabled = true; });
      }, 0);
    });
  });

  /* ---------------------------------------------------------------- lista de notas */
  function post(dados) {
    var fd = new FormData();
    Object.keys(dados).forEach(function (k) { fd.append(k, dados[k]); });
    return w.fetch('notas-fiscais.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); });
  }

  function sincronizar(id, silencioso) {
    return post({ acao: 'sync', nota_id: id }).then(function (j) {
      if (j && j.status && j.status !== 'processando' && j.status !== 'enviando') { w.location.reload(); return true; }
      if (!silencioso) aviso((j && j.msg) ? j.msg : 'Ainda em processamento na prefeitura.', j && j.ok === false ? 'err' : '');
      return false;
    }).catch(function () { if (!silencioso) aviso('Não consegui atualizar agora.', 'err'); return false; });
  }

  d.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-nf-sync]');
    if (!b) return;
    b.setAttribute('aria-busy', 'true');
    sincronizar(b.getAttribute('data-nf-sync'), false).then(function () { b.removeAttribute('aria-busy'); });
  });

  var emAndamento = $$('.nf-nota[data-status="processando"], .nf-nota[data-status="enviando"]');
  if (emAndamento.length) {
    var rodadas = 0;
    var timer = w.setInterval(function () {
      rodadas++;
      if (rodadas > 40 || d.hidden) { if (rodadas > 40) w.clearInterval(timer); return; }
      emAndamento.forEach(function (el) { sincronizar(el.getAttribute('data-nota'), true); });
    }, 6000);
  }

  d.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-nf-cancelar]');
    if (!b) return;
    var dlg = d.getElementById('nfDlgCancelar');
    if (!dlg) return;
    dlg.querySelector('input[name="nota_id"]').value = b.getAttribute('data-nf-cancelar');
    dlg.querySelector('[data-nf-canc-nome]').textContent = 'Nota de ' + (b.getAttribute('data-nome') || '');
    abrir(dlg);
    var t = dlg.querySelector('textarea'); if (t) { t.value = ''; setTimeout(function () { t.focus(); }, 60); }
  });

  /* ---------------------------------------------------------------- outras cobranças */
  d.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-nf-pagar]');
    if (!b) return;
    var dlg = d.getElementById('nfDlgPagar');
    if (!dlg) return;
    dlg.querySelector('input[name="cob_id"]').value = b.getAttribute('data-nf-pagar');
    dlg.querySelector('[data-nf-pag-resumo]').textContent = (b.getAttribute('data-nome') || '') + ' · ' + (b.getAttribute('data-valor') || '');
    var f = dlg.querySelector('select[name="pago_forma"]'); if (f) f.value = b.getAttribute('data-forma') || '';
    abrir(dlg);
  });

  /* ---------------------------------------------------------------- configuração */
  $$('[data-nf-ver-token]').forEach(function (b) {
    b.addEventListener('click', function () {
      var inp = b.parentNode.querySelector('input');
      if (!inp) return;
      var ver = inp.type === 'password';
      inp.type = ver ? 'text' : 'password';
      var ic = b.querySelector('.material-symbols-outlined'); if (ic) ic.textContent = ver ? 'visibility_off' : 'visibility';
    });
  });

  var fCfg = $('[data-nf-form-config]');
  if (fCfg) {
    var ambIni = raiz.getAttribute('data-ambiente');
    fCfg.addEventListener('submit', function (e) {
      var sel = fCfg.querySelector('input[name="ambiente"]:checked');
      if (sel && sel.value === 'producao' && ambIni !== 'producao' && !fCfg.__ok) {
        e.preventDefault();
        var msg = 'Ligar o ambiente de PRODUÇÃO? As próximas notas vão de verdade para a prefeitura e valem como documento fiscal.';
        if (VN.confirm) VN.confirm(msg, { danger: true, okText: 'Ligar produção' }).then(function (ok) { if (ok) { fCfg.__ok = true; fCfg.submit(); } });
        else if (w.confirm(msg)) { fCfg.__ok = true; fCfg.submit(); }
      }
    });
  }

  var fServ = $('[data-nf-form-serv]');
  if (fServ) {
    var cod = fServ.querySelector('input[name="codigo"]');
    cod.addEventListener('input', function () {
      var dg = digitos(cod.value).slice(0, 6), s = dg;
      if (dg.length > 4) s = dg.slice(0, 2) + '.' + dg.slice(2, 4) + '.' + dg.slice(4);
      else if (dg.length > 2) s = dg.slice(0, 2) + '.' + dg.slice(2);
      cod.value = s;
    });
    fServ.addEventListener('submit', function (e) {
      var nome = fServ.querySelector('input[name="nome"]').value.trim();
      if (nome.length < 3) { e.preventDefault(); aviso('Dê um nome ao serviço (mínimo 3 letras).', 'err'); fServ.querySelector('input[name="nome"]').focus(); return; }
      if (digitos(cod.value).length !== 6) { e.preventDefault(); aviso('O código tem 6 números (ex.: 01.07.01).', 'err'); cod.focus(); }
    });
  }

  /* ================================================================ NOVA NOTA */
  var form = d.getElementById('nfForm');
  if (!form) return;

  var dadosEl = d.getElementById('nfDados');
  var DADOS = { clientes: [], sede_ibge: '3547809', hoje: '' };
  try { DADOS = JSON.parse(dadosEl.textContent); } catch (err) { /* segue sem a lista */ }
  var HOJE = DADOS.hoje || new Date().toISOString().slice(0, 10);

  function campo(nome) { return form.elements[nome]; }
  function val(nome) { var c = campo(nome); return c ? String(c.value || '') : ''; }
  function set(nome, v) { var c = campo(nome); if (c) c.value = v == null ? '' : v; }

  /* ---- validações (iguais às do servidor, _vn_nf_lib.php) */
  function cpfOk(c) {
    c = digitos(c);
    if (c.length !== 11 || /^(\d)\1{10}$/.test(c)) return false;
    for (var t = 9; t < 11; t++) {
      var s = 0;
      for (var i = 0; i < t; i++) s += parseInt(c.charAt(i), 10) * ((t + 1) - i);
      if (parseInt(c.charAt(t), 10) !== ((10 * s) % 11) % 10) return false;
    }
    return true;
  }
  function cnpjOk(c) {
    c = digitos(c);
    if (c.length !== 14 || /^(\d)\1{13}$/.test(c)) return false;
    var pesos = [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]];
    for (var n = 0; n < 2; n++) {
      var s = 0;
      for (var i = 0; i < pesos[n].length; i++) s += parseInt(c.charAt(i), 10) * pesos[n][i];
      var r = s % 11, dv = r < 2 ? 0 : 11 - r;
      if (parseInt(c.charAt(12 + n), 10) !== dv) return false;
    }
    return true;
  }
  function dataOk(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || '');
    if (!m) return false;
    var y = +m[1], mo = +m[2], di = +m[3], dt = new Date(y, mo - 1, di);
    return y >= 2000 && y <= 2100 && dt.getFullYear() === y && dt.getMonth() === mo - 1 && dt.getDate() === di;
  }
  function dinheiro(s) {
    s = String(s || '').replace(/[R$\s]/g, '');
    if (s.indexOf(',') !== -1) s = s.replace(/\./g, '');
    return parseFloat(s.replace(',', '.')) || 0;
  }
  function brl(n) { return 'R$ ' + (n || 0).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
  function dataBr(s) { return dataOk(s) ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : '—'; }

  var REGRAS = {
    tomador_nome: function (v) { return v.trim().length >= 3 ? '' : 'Informe o nome ou a razão social do cliente.'; },
    tomador_doc: function (v) {
      var g = digitos(v);
      if (!g) return 'Informe o CPF ou o CNPJ do cliente.';
      if (g.length === 11) return cpfOk(g) ? '' : 'Este CPF não é válido. Confira os números.';
      if (g.length === 14) return cnpjOk(g) ? '' : 'Este CNPJ não é válido. Confira os números.';
      return 'CPF tem 11 números e CNPJ tem 14.';
    },
    tomador_email: function (v) {
      v = v.trim();
      if (!v) return 'Informe o e-mail do cliente (a nota é enviada para ele).';
      return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v) ? '' : 'Este e-mail não parece válido.';
    },
    tomador_telefone: function (v) { var g = digitos(v); return (g === '' || (g.length >= 10 && g.length <= 13)) ? '' : 'Telefone com DDD, por exemplo (11) 91234-5678.'; },
    tomador_cep: function (v) { return digitos(v).length === 8 ? '' : 'Informe o CEP com 8 números.'; },
    tomador_logradouro: function (v) { return v.trim() ? '' : 'Informe a rua ou avenida.'; },
    tomador_numero: function (v) { return v.trim() ? '' : 'Informe o número (ou S/N).'; },
    tomador_bairro: function (v) { return v.trim() ? '' : 'Informe o bairro.'; },
    tomador_cidade: function (v) { return v.trim() ? '' : 'Informe a cidade.'; },
    tomador_uf: function (v) { return v ? '' : 'Escolha o estado (UF).'; },
    tomador_ibge: function (v) { return digitos(v).length === 7 ? '' : 'Falta o código IBGE da cidade (7 números). Preencher o CEP já traz esse código.'; },
    servico_id: function (v) { return v ? '' : 'Escolha o serviço prestado.'; },
    descricao: function (v) {
      var n = v.trim().length;
      if (n < 15) return 'Descreva o serviço (mínimo 15 letras) para constar na nota.';
      return n > 2000 ? 'A descrição passou de 2000 letras. Resuma um pouco.' : '';
    },
    valor: function (v) { return dinheiro(v) > 0 ? '' : 'Informe o valor do serviço (maior que zero).'; },
    competencia: function (v) {
      if (!dataOk(v)) return 'Informe a data em que o serviço foi prestado.';
      return v > HOJE ? 'A data do serviço não pode ser no futuro.' : '';
    },
    local_ibge: function (v) { return digitos(v).length === 7 ? '' : 'Informe o código IBGE do município onde o serviço foi feito (7 números).'; },
    iss_retido: function (v) { return (v === '0' || v === '1') ? '' : 'Diga se o ISS fica retido pelo cliente.'; },
    cob_vencimento: function (v) { return dataOk(v) ? '' : 'Informe o vencimento da cobrança.'; },
    cob_forma: function (v) { return v ? '' : 'Escolha como o cliente vai pagar.'; }
  };
  var ORDEM = ['tomador_nome', 'tomador_doc', 'tomador_email', 'tomador_telefone', 'tomador_cep', 'tomador_numero', 'tomador_logradouro', 'tomador_bairro', 'tomador_cidade', 'tomador_uf', 'tomador_ibge',
    'servico_id', 'descricao', 'valor', 'competencia', 'local_ibge', 'iss_retido', 'cob_vencimento', 'cob_forma'];

  function valorDe(nome) {
    if (nome === 'iss_retido') { var r = form.querySelector('input[name="iss_retido"]:checked'); return r ? r.value : ''; }
    return val(nome);
  }
  function erroDe(nome) { return REGRAS[nome] ? REGRAS[nome](valorDe(nome)) : ''; }
  function caixa(nome) { return form.querySelector('[data-campo="' + nome + '"]'); }

  function mostrar(nome, msg) {
    var cx = caixa(nome);
    if (!cx) return;
    var s = cx.querySelector('.nf-erro');
    cx.classList.toggle('is-erro', !!msg);
    cx.classList.toggle('is-ok', !msg && !!valorDe(nome) && nome !== 'tomador_telefone');
    if (s) { s.textContent = msg || ''; s.hidden = !msg; }
    var inp = cx.querySelector('input:not([type="hidden"]):not([hidden]),select,textarea');
    if (inp && nome !== 'iss_retido') { if (msg) inp.setAttribute('aria-invalid', 'true'); else inp.removeAttribute('aria-invalid'); }
  }
  function conferir(nome) { var m = erroDe(nome); mostrar(nome, m); return m; }

  function focar(nome) {
    var cx = caixa(nome);
    if (!cx) return;
    var inp = cx.querySelector('input:not([type="hidden"]):not([hidden]),select,textarea');
    cx.scrollIntoView({ behavior: 'smooth', block: 'center' });
    if (inp) setTimeout(function () { try { inp.focus({ preventScroll: true }); } catch (e) { inp.focus(); } }, 280);
  }

  /* ---- máscaras */
  function mascaraDoc(v) {
    var g = digitos(v).slice(0, 14);
    if (g.length <= 11) return g.replace(/^(\d{3})(\d)/, '$1.$2').replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d)/, '.$1-$2');
    return g.replace(/^(\d{2})(\d)/, '$1.$2').replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d)/, '.$1/$2').replace(/(\d{4})(\d)/, '$1-$2');
  }
  function mascaraCep(v) { var g = digitos(v).slice(0, 8); return g.length > 5 ? g.slice(0, 5) + '-' + g.slice(5) : g; }
  function mascaraTel(v) {
    var g = digitos(v);
    if (g.length > 11) return g.slice(0, 13);
    if (g.length > 10) return '(' + g.slice(0, 2) + ') ' + g.slice(2, 7) + '-' + g.slice(7);
    if (g.length > 6) return '(' + g.slice(0, 2) + ') ' + g.slice(2, 6) + '-' + g.slice(6);
    if (g.length > 2) return '(' + g.slice(0, 2) + ') ' + g.slice(2);
    return g;
  }
  function mascaraDinheiro(v) {
    var g = digitos(v).replace(/^0+/, '');
    if (!g) return '';
    while (g.length < 3) g = '0' + g;
    var inteiro = g.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return inteiro + ',' + g.slice(-2);
  }
  function aplicarMascara(nome, fn) {
    var c = campo(nome);
    if (!c) return;
    c.addEventListener('input', function () { c.value = fn(c.value); });
    c.value = fn(c.value);
  }
  aplicarMascara('tomador_doc', mascaraDoc);
  aplicarMascara('tomador_cep', mascaraCep);
  aplicarMascara('tomador_telefone', mascaraTel);
  aplicarMascara('valor', mascaraDinheiro);
  aplicarMascara('tomador_ibge', function (v) { return digitos(v).slice(0, 7); });

  /* ---- contador da descrição */
  var desc = campo('descricao'), cont = $('[data-nf-cont]', form);
  function atualizaCont() { if (cont && desc) cont.textContent = desc.value.length + ' / 2000'; }
  if (desc) { desc.addEventListener('input', atualizaCont); atualizaCont(); }

  /* ---- onde o serviço foi feito */
  var tipoLocal = $('[data-nf-local-tipo]', form), outroLocal = d.getElementById('nfLocalOutro');
  function aplicaLocal() {
    var t = tipoLocal.value;
    outroLocal.hidden = t !== 'outro';
    if (t === 'sede') set('local_ibge', DADOS.sede_ibge);
    else if (t === 'cliente') set('local_ibge', digitos(val('tomador_ibge')));
    else set('local_ibge', digitos(outroLocal.value).slice(0, 7));
    if (touched.local_ibge) conferir('local_ibge');
    resumo();
  }
  if (tipoLocal) {
    var atual = digitos(val('local_ibge'));
    if (!atual || atual === DADOS.sede_ibge) tipoLocal.value = 'sede';
    else if (atual === digitos(val('tomador_ibge'))) tipoLocal.value = 'cliente';
    else { tipoLocal.value = 'outro'; outroLocal.value = atual; }
    tipoLocal.addEventListener('change', aplicaLocal);
    outroLocal.addEventListener('input', function () { outroLocal.value = digitos(outroLocal.value).slice(0, 7); aplicaLocal(); });
  }

  /* ---- empresa emissora (só aparece quando há mais de uma): troca serviços e sede sem recarregar */
  var selEmpresa = d.getElementById('nfEmpresa');
  if (selEmpresa) {
    var EMPRESAS = {};
    (DADOS.empresas || []).forEach(function (e) { EMPRESAS[String(e.id)] = e; });
    var SERV_POR_EMPRESA = DADOS.servicos_por_empresa || {};
    var sedeOpt = $('[data-nf-sede-opt]', form);
    function rotuloSede(e) {
      return (e && e.municipio_nome) ? ('Em ' + e.municipio_nome + (e.uf ? '/' + e.uf : '') + ' (nossa sede)') : 'Na sede da empresa';
    }
    function trocarEmpresa() {
      var emp = EMPRESAS[selEmpresa.value];
      DADOS.sede_ibge = emp ? emp.municipio_ibge : DADOS.sede_ibge;
      if (sedeOpt) sedeOpt.textContent = rotuloSede(emp);
      var selServ = campo('servico_id'), lista = SERV_POR_EMPRESA[selEmpresa.value] || [], atualServ = selServ.value;
      selServ.innerHTML = '';
      var vazio = d.createElement('option'); vazio.value = ''; vazio.textContent = 'Escolha o serviço…'; selServ.appendChild(vazio);
      lista.forEach(function (s) {
        var o = d.createElement('option');
        o.value = String(s.id); o.textContent = s.nome + ' (código ' + s.codigo + ')'; o.setAttribute('data-codigo', s.codigo);
        selServ.appendChild(o);
      });
      selServ.value = lista.some(function (s) { return String(s.id) === atualServ; }) ? atualServ : '';
      if (touched.servico_id) conferir('servico_id');
      if (tipoLocal && tipoLocal.value === 'sede') aplicaLocal();
      atualizaFaltam(); resumo();
    }
    selEmpresa.addEventListener('change', trocarEmpresa);
  }

  /* ---- CEP -> endereço (ViaCEP, direto do navegador) */
  var dicaCep = $('[data-nf-cep-estado]', form);
  function dica(txt, cls) { if (dicaCep) { dicaCep.textContent = txt || ''; dicaCep.className = 'nf-dica' + (cls ? ' ' + cls : ''); } }
  var cepBusca = 0;
  function buscarCep(sobrescrever) {
    var cep = digitos(val('tomador_cep'));
    if (cep.length !== 8) { dica(''); return; }
    var minha = ++cepBusca, ctl = ('AbortController' in w) ? new AbortController() : null;
    var tempo = setTimeout(function () { if (ctl) ctl.abort(); }, 7000);
    dica('Buscando o endereço…');
    w.fetch('https://viacep.com.br/ws/' + cep + '/json/', ctl ? { signal: ctl.signal } : {}).then(function (r) { return r.json(); }).then(function (j) {
      clearTimeout(tempo);
      if (minha !== cepBusca) return;
      if (!j || j.erro) { dica('CEP não encontrado. Preencha o endereço à mão (e o código IBGE).', 'bad'); return; }
      var m = { tomador_logradouro: j.logradouro, tomador_bairro: j.bairro, tomador_cidade: j.localidade, tomador_uf: j.uf, tomador_ibge: j.ibge };
      Object.keys(m).forEach(function (k) {
        if (!m[k]) return;
        if (sobrescrever || !val(k).trim()) { set(k, m[k]); if (touched[k] || sobrescrever) conferir(k); }
      });
      dica('Endereço encontrado: ' + (j.localidade || '') + '/' + (j.uf || '') + '.', 'ok');
      if (tipoLocal && tipoLocal.value === 'cliente') aplicaLocal();
      atualizaFaltam(); resumo();
    }).catch(function () {
      clearTimeout(tempo);
      if (minha === cepBusca) dica('Não consegui buscar o CEP agora. Preencha o endereço à mão (inclusive o código IBGE).', 'bad');
    });
  }
  var inCep = campo('tomador_cep');
  inCep.addEventListener('input', function () { if (digitos(inCep.value).length === 8) buscarCep(true); else dica(''); });

  /* ---- cliente cadastrado -> preenche */
  var selCli = campo('cliente_id');
  function mapaCliente() { var m = {}; (DADOS.clientes || []).forEach(function (c) { m[c.id] = c; }); return m; }
  var CLIENTES = mapaCliente();
  function preencherCliente() {
    var c = CLIENTES[parseInt(selCli.value, 10)];
    if (!c) return;
    set('tomador_nome', c.nome);
    set('tomador_doc', mascaraDoc(c.doc));
    set('tomador_im', c.im);
    set('tomador_email', c.email);
    set('tomador_telefone', mascaraTel(c.tel));
    set('tomador_cep', mascaraCep(c.cep));
    set('tomador_logradouro', c.logradouro);
    set('tomador_numero', c.numero);
    set('tomador_complemento', c.complemento);
    set('tomador_bairro', c.bairro);
    set('tomador_cidade', c.cidade);
    set('tomador_uf', c.uf);
    set('tomador_ibge', '');
    ORDEM.forEach(function (n) { delete touched[n]; mostrar(n, ''); });
    var faltou = ORDEM.filter(function (n) { return n.indexOf('tomador_') === 0 && n !== 'tomador_telefone' && erroDe(n); });
    aviso(faltou.length ? 'Dados do cliente preenchidos. Complete o que faltar (será marcado ao emitir).' : 'Dados do cliente preenchidos.', 'ok');
    if (digitos(c.cep).length === 8) buscarCep(!c.logradouro);
    atualizaFaltam(); resumo();
  }
  if (selCli) selCli.addEventListener('change', preencherCliente);

  /* ---- conferência ao digitar / sair do campo */
  var touched = {};
  ORDEM.forEach(function (nome) {
    var cx = caixa(nome);
    if (!cx) return;
    $$('input,select,textarea', cx).forEach(function (el) {
      if (el.type === 'hidden') return;
      var marca = function () { touched[nome] = true; };
      el.addEventListener('blur', function () { marca(); conferir(nome); atualizaFaltam(); });
      el.addEventListener('input', function () { if (touched[nome]) conferir(nome); atualizaFaltam(); resumo(); if (nome === 'tomador_ibge' && tipoLocal && tipoLocal.value === 'cliente') aplicaLocal(); });
      el.addEventListener('change', function () { marca(); conferir(nome); atualizaFaltam(); resumo(); });
    });
  });

  /* ---- "faltam N campos" e resumo lateral */
  var elFaltam = $('[data-nf-faltam]', form), elMini = $('[data-nf-faltam-mini]', form);
  function listaFaltam() { return ORDEM.filter(function (n) { return erroDe(n) !== '' && !(n === 'tomador_telefone'); }); }
  function atualizaFaltam() {
    var f = listaFaltam();
    if (elFaltam) {
      if (!f.length) { elFaltam.className = 'nf-faltam pronto'; elFaltam.textContent = 'Tudo preenchido. Pode conferir e emitir.'; }
      else {
        elFaltam.className = 'nf-faltam falta';
        elFaltam.innerHTML = '';
        var t = d.createElement('span'); t.textContent = f.length === 1 ? 'Falta 1 campo:' : 'Faltam ' + f.length + ' campos:'; elFaltam.appendChild(t);
        var ul = d.createElement('ul');
        f.forEach(function (n) {
          var li = d.createElement('li'), b = d.createElement('button');
          b.type = 'button'; b.textContent = (caixa(n) && caixa(n).getAttribute('data-rotulo')) || n;
          b.addEventListener('click', function () { focar(n); });
          li.appendChild(b); ul.appendChild(li);
        });
        elFaltam.appendChild(ul);
      }
    }
    if (elMini) {
      elMini.className = 'nf-bottom-txt ' + (f.length ? 'falta' : 'pronto');
      elMini.textContent = f.length ? (f.length === 1 ? 'Falta 1 campo' : 'Faltam ' + f.length + ' campos') : 'Tudo preenchido';
    }
  }
  function resumo() {
    var r = function (k, v) { var e = $('[data-nf-r="' + k + '"]', form); if (e) e.textContent = v; };
    r('cliente', val('tomador_nome').trim() || '—');
    var so = campo('servico_id'), opt = so && so.options[so.selectedIndex];
    r('servico', opt && opt.value ? opt.textContent.replace(/\s*\(código.*$/, '') : '—');
    r('venc', dataBr(val('cob_vencimento')));
    r('valor', brl(dinheiro(val('valor'))));
  }

  /* ---- enviar: conferir -> janela de revisão -> emitir */
  var dlg = d.getElementById('nfDlgConferir');
  function linha(k, v) { var di = d.createElement('div'), dt = d.createElement('dt'), dd = d.createElement('dd'); dt.textContent = k; dd.textContent = v; dd.style.whiteSpace = 'pre-line'; di.appendChild(dt); di.appendChild(dd); return di; }
  function montarRevisao() {
    var dl = $('[data-nf-conferir]', dlg), g = digitos(val('tomador_doc'));
    dl.innerHTML = '';
    var so = campo('servico_id'), opt = so.options[so.selectedIndex];
    var end = val('tomador_logradouro') + ', ' + val('tomador_numero') + (val('tomador_complemento') ? ' - ' + val('tomador_complemento') : '') + '\n' + val('tomador_bairro') + ' · ' + val('tomador_cidade') + '/' + val('tomador_uf') + ' · CEP ' + val('tomador_cep');
    var local = tipoLocal.value === 'sede' ? 'Santo André (sede) · IBGE ' + val('local_ibge') : (tipoLocal.value === 'cliente' ? 'Cidade do cliente · IBGE ' + val('local_ibge') : 'IBGE ' + val('local_ibge'));
    var fp = campo('cob_forma'), fo = fp.options[fp.selectedIndex];
    [
      ['Cliente', val('tomador_nome')], [g.length === 14 ? 'CNPJ' : 'CPF', mascaraDoc(g)], ['E-mail', val('tomador_email')],
      ['Telefone', val('tomador_telefone') || 'não informado'], ['Endereço', end],
      ['Serviço', opt ? opt.textContent : ''], ['Descrição', val('descricao').trim()],
      ['Valor', brl(dinheiro(val('valor')))], ['Data do serviço', dataBr(val('competencia'))], ['Local do serviço', local],
      ['ISS retido', valorDe('iss_retido') === '1' ? 'Sim' : 'Não'],
      ['Cobrança', 'vence ' + dataBr(val('cob_vencimento')) + ' · ' + (fo ? fo.textContent : '')]
    ].forEach(function (p) { dl.appendChild(linha(p[0], p[1])); });
    var er = $('[data-nf-conf-erro]', dlg); er.hidden = true; er.textContent = '';
  }

  function validarTudo() {
    var primeiro = '', qtd = 0;
    ORDEM.forEach(function (n) {
      touched[n] = true;
      var m = conferir(n);
      if (m) { qtd++; if (!primeiro) primeiro = n; }
    });
    atualizaFaltam();
    return { primeiro: primeiro, qtd: qtd };
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var r = validarTudo();
    if (r.qtd) {
      aviso(r.qtd === 1 ? 'Falta 1 campo obrigatório.' : 'Faltam ' + r.qtd + ' campos obrigatórios. Veja os avisos em vermelho.', 'err');
      focar(r.primeiro);
      return;
    }
    montarRevisao();
    abrir(dlg);
  });

  var btConfirmar = $('[data-nf-confirmar]', dlg);
  btConfirmar.addEventListener('click', function () {
    var r = validarTudo();
    if (r.qtd) { dlg.close(); focar(r.primeiro); return; }
    var txtOriginal = btConfirmar.innerHTML;
    btConfirmar.disabled = true; btConfirmar.setAttribute('aria-busy', 'true');
    btConfirmar.textContent = 'Enviando para a prefeitura…';
    var er = $('[data-nf-conf-erro]', dlg);
    var libera = function () { btConfirmar.disabled = false; btConfirmar.removeAttribute('aria-busy'); btConfirmar.innerHTML = txtOriginal; };
    w.fetch(form.getAttribute('action') || 'notas-fiscais.php?aba=nova', { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (resp) { return resp.json(); })
      .then(function (j) {
        if (j && j.erros) {
          dlg.close();
          Object.keys(j.erros).forEach(function (n) { touched[n] = true; mostrar(n, j.erros[n]); });
          var p = ORDEM.filter(function (n) { return j.erros[n]; })[0] || Object.keys(j.erros)[0];
          aviso(j.msg || 'Corrija os campos em vermelho.', 'err');
          libera(); atualizaFaltam(); if (p) focar(p);
          return;
        }
        if (j && j.ok) { w.location.href = j.redirect || 'notas-fiscais.php'; return; }
        if (j && j.id) { w.location.href = j.redirect || 'notas-fiscais.php'; return; }
        er.textContent = (j && j.msg) || 'Não foi possível emitir. Tente de novo.'; er.hidden = false; libera();
      })
      .catch(function () {
        er.textContent = 'Não consegui falar com o servidor. Confira a internet. Se a nota já tiver sido enviada, ela aparece na lista (aba Notas).'; er.hidden = false; libera();
      });
  });

  atualizaFaltam();
  resumo();
  if (form.querySelector('.is-erro')) { var p1 = ORDEM.filter(function (n) { var c = caixa(n); return c && c.classList.contains('is-erro'); })[0]; if (p1) focar(p1); }
})(window, document);
