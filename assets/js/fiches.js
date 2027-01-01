/* Tableaux larges : sous la largeur où ils tiennent, chaque ligne devient une fiche (mise en page dans page.css).
   Ce script écrit l'intitulé de la colonne sur chaque case et rappelle les rôles du tableau, que la mise en grille
   fait perdre à certains lecteurs d'écran. Sans lui, le tableau reste entier et défile dans son cadre. */
(function () {
  'use strict';
  function chaque(liste, faire) { Array.prototype.forEach.call(liste, faire); }
  function role(liste, nom) { chaque(liste, function (e) { e.setAttribute('role', nom); }); }
  chaque(document.querySelectorAll('.tb .t, .tb2-t'), function (table) {
    var titres = [];
    chaque(table.querySelectorAll('thead th'), function (th) {
      for (var i = 0; i < th.colSpan; i++) titres.push(i ? '' : th.textContent.trim());
    });
    // Un tableau de quatre petites colonnes tient sur un téléphone : il reste un tableau. Avec des adresses, non.
    if (titres.length < (table.classList.contains('t') || table.querySelector('tbody small') ? 4 : 5)) return;
    chaque(table.querySelectorAll('tbody tr, tfoot tr'), function (ligne) {
      var colonne = 0;
      chaque(ligne.cells, function (c) {
        c.setAttribute('data-titre', titres[colonne] || '');
        if (!c.textContent.trim() && !c.querySelector(':not(br)')) c.classList.add('vide');
        colonne += c.colSpan;
      });
    });
    role([table], 'table');
    role(table.querySelectorAll('thead, tbody, tfoot'), 'rowgroup');
    role(table.rows, 'row');
    role(table.querySelectorAll('thead th'), 'columnheader');
    role(table.querySelectorAll('tbody th, tfoot th'), 'rowheader');
    role(table.querySelectorAll('td'), 'cell');
    chaque(table.querySelectorAll('tbody tr'), function (ligne) { if (!ligne.querySelector('th') && ligne.cells[0]) ligne.cells[0].setAttribute('role', 'rowheader'); });
    table.classList.add('en-fiches');
    table.parentNode.classList.add('cadre-fiches');
  });
})();
