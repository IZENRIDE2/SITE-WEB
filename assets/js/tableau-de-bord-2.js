/* Tableaux de bord de l'espace pro : lecture d'une barre au clic, et classement replié à 10 lignes.
   Sans ce script, la page reste complète : toutes les lignes sont affichées, chaque barre porte son infobulle. */
(function () {
  'use strict';
  document.querySelectorAll('.tb2-graph').forEach(function (graph) {
    var cibles = {};
    graph.querySelectorAll('[data-tb2]').forEach(function (e) { cibles[e.getAttribute('data-tb2')] = e; });
    var barres = graph.querySelectorAll('.tb2-barre');
    barres.forEach(function (barre) {
      barre.addEventListener('click', function () {
        barres.forEach(function (b) { b.setAttribute('aria-pressed', b === barre ? 'true' : 'false'); });
        if (cibles.valeur) cibles.valeur.textContent = barre.getAttribute('data-valeur');
        if (cibles.nom) cibles.nom.textContent = barre.getAttribute('data-nom');
        var detail = barre.getAttribute('data-detail');
        if (cibles.detail) cibles.detail.textContent = detail ? ' · ' + detail : '';
      });
    });
  });
  document.querySelectorAll('[data-tb2-bascule]').forEach(function (bouton) {
    var carte = bouton.closest('.tb2-carte');
    if (!carte) return;
    function poser(replie) {
      carte.classList.toggle('tb2-replie', replie);
      bouton.textContent = bouton.getAttribute(replie ? 'data-tout' : 'data-moins');
      bouton.setAttribute('aria-expanded', replie ? 'false' : 'true');
    }
    bouton.hidden = false;
    poser(true);
    bouton.addEventListener('click', function () { poser(!carte.classList.contains('tb2-replie')); });
  });
})();
