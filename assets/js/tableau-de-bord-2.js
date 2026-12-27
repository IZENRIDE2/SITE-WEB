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
  /* Recherche et filtres du classement. Dès qu'un filtre est posé, toutes les lignes comptent, pas seulement les 10 premières. */
  function simple(t) { return (t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  document.querySelectorAll('[data-tb2-filtres]').forEach(function (zone) {
    var carte = zone.closest('.tb2-carte');
    if (!carte) return;
    var lignes = carte.querySelectorAll('tbody tr');
    var cherche = zone.querySelector('[data-tb2-cherche]');
    var enseigne = zone.querySelector('[data-tb2-enseigne]');
    var compte = zone.querySelector('[data-tb2-compte]');
    var nombre = zone.querySelector('[data-tb2-nombre]');
    var bascule = carte.querySelector('[data-tb2-bascule]');
    function appliquer() {
      var q = simple(cherche && cherche.value).trim();
      var e = enseigne ? enseigne.value : '';
      var c = compte ? compte.value : '';
      var actif = q !== '' || e !== '' || c !== '';
      var vus = 0;
      lignes.forEach(function (ligne) {
        var nom = ligne.querySelector('th');
        var garde = (!q || simple(nom && nom.textContent).indexOf(q) !== -1)
          && (!e || ligne.getAttribute('data-enseigne') === e)
          && (!c || ligne.getAttribute('data-compte') === c);
        ligne.hidden = !garde;
        if (garde) vus++;
      });
      carte.classList.toggle('tb2-filtre', actif);
      if (bascule) bascule.hidden = actif;
      if (nombre) nombre.textContent = actif ? vus + (vus > 1 ? ' magasins trouvés' : ' magasin trouvé') + ' sur ' + lignes.length : '';
    }
    zone.hidden = false;
    [cherche, enseigne, compte].forEach(function (champ) {
      if (champ) { champ.addEventListener('input', appliquer); champ.addEventListener('change', appliquer); }
    });
  });
})();
