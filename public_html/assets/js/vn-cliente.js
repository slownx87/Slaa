/* =========================================================================
   VN System — Área do cliente (painel-cliente.php) · v1
   Filtro por situação (Todas, Em aberto, ...) e busca na lista de OS. Sem JavaScript a lista aparece inteira.
   ========================================================================= */
(function () {
  'use strict';
  var root = document.getElementById('pcRoot');
  var lista = document.getElementById('pcLista');
  if (!root || !lista) return;

  var cartoes = Array.prototype.slice.call(lista.querySelectorAll('.pc-os'));
  var botoes = Array.prototype.slice.call(root.querySelectorAll('[data-filtro]'));
  var campo = document.getElementById('pcBusca');
  var vazio = document.getElementById('pcVazio');
  var filtro = 'todas';

  function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }

  function aplicar() {
    var termo = campo ? norm(campo.value).trim() : '';
    var visiveis = 0;
    cartoes.forEach(function (c) {
      var ok = (filtro === 'todas' || c.getAttribute('data-status') === filtro) &&
               (termo === '' || norm(c.getAttribute('data-busca')).indexOf(termo) !== -1);
      c.hidden = !ok;
      if (ok) visiveis++;
    });
    if (vazio) vazio.hidden = visiveis > 0;
  }

  botoes.forEach(function (b) {
    b.addEventListener('click', function () {
      filtro = b.getAttribute('data-filtro');
      botoes.forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      aplicar();
    });
  });
  if (campo) campo.addEventListener('input', aplicar);
})();
