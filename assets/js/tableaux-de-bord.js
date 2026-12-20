/* Tableaux de bord de démonstration : graphique à onglets et calcul d'audience d'une campagne.
   Toutes les valeurs sont fictives ; rien n'est envoyé ni enregistré. */
(function () {
  'use strict';
  var SVG = 'http://www.w3.org/2000/svg';
  var SEMAINES = ['S39', 'S40', 'S41', 'S42', 'S43', 'S44', 'S45', 'S46', 'S47', 'S48', 'S49', 'S50'];
  function el(nom, attributs, texte) {
    var e = nom === 'svg' || nom === 'rect' || nom === 'line' || nom === 'text' || nom === 'g' ? document.createElementNS(SVG, nom) : document.createElement(nom);
    Object.keys(attributs || {}).forEach(function (k) { e.setAttribute(k, attributs[k]); });
    if (texte !== undefined) e.textContent = texte;
    return e;
  }
  function nombre(v, euros) {
    return v.toLocaleString('fr-FR', euros ? { minimumFractionDigits: 2, maximumFractionDigits: 2 } : {}) + (euros ? ' €' : '');
  }

  function graphique(racine) {
    var mesures;
    try { mesures = JSON.parse(racine.getAttribute('data-mesures')); } catch (e) { return; }
    var semaines = SEMAINES;
    try { var s = JSON.parse(racine.getAttribute('data-semaines')); if (Array.isArray(s) && s.length) semaines = s; } catch (e) { /* étiquettes par défaut */ }
    var cles = Object.keys(mesures);
    var etat = { mesure: cles[0], semaine: semaines.length - 1 };
    function dessiner() {
      var m = mesures[etat.mesure];
      racine.textContent = '';
      var tete = el('div', { 'class': 'tb-graph-tete' });
      tete.appendChild(el('h2', {}, m.titre));
      var onglets = el('div', { 'class': 'tb-onglets', role: 'group', 'aria-label': 'Mesure affichée' });
      cles.forEach(function (c) {
        var b = el('button', { type: 'button', 'aria-pressed': c === etat.mesure ? 'true' : 'false' }, mesures[c].nom);
        b.addEventListener('click', function () { etat.mesure = c; dessiner(); racine.querySelector('[aria-pressed="true"]').focus(); });
        onglets.appendChild(b);
      });
      if (cles.length > 1) tete.appendChild(onglets);
      racine.appendChild(tete);
      var lecture = el('p', { 'class': 'tb-lecture', 'aria-live': 'polite' });
      var valeur = el('b');
      var legende = el('span');
      lecture.appendChild(valeur); lecture.appendChild(document.createTextNode(' ')); lecture.appendChild(legende);
      racine.appendChild(lecture);
      var svg = el('svg', { viewBox: '0 0 720 240', role: 'group', 'aria-label': m.titre + ', 12 semaines' });
      for (var k = 0; k <= 4; k++) {
        svg.appendChild(el('line', { 'class': 'tb-repere', x1: 44, x2: 712, y1: 200 - k * 44, y2: 200 - k * 44 }));
        svg.appendChild(el('text', { 'class': 'tb-axe', x: 36, y: 204 - k * 44, 'text-anchor': 'end' }, Math.round((m.max / 4) * k).toLocaleString('fr-FR')));
      }
      var barres = [];
      function choisir(i) {
        etat.semaine = i;
        barres.forEach(function (b, j) { b.setAttribute('class', j === i ? 'tb-barre tb-barre-choisie' : 'tb-barre'); });
        valeur.textContent = nombre(m.valeurs[i], m.euros);
        legende.textContent = m.unite + ' · semaine ' + semaines[i].slice(1);
      }
      m.valeurs.forEach(function (v, i) {
        var h = Math.round((v / Math.max(m.max, 1)) * 176);
        var x = 44 + i * 55.67 + 9.8;
        var barre = el('rect', { x: x.toFixed(1), y: 200 - h, width: 36, height: h, rx: 4 });
        barres.push(barre);
        svg.appendChild(barre);
        svg.appendChild(el('text', { 'class': 'tb-axe', x: (x + 18).toFixed(1), y: 222, 'text-anchor': 'middle' }, semaines[i]));
        var zone = el('rect', { 'class': 'tb-zone', x: (44 + i * 55.67).toFixed(1), y: 8, width: 55, height: 200, tabindex: 0, role: 'img',
          'aria-label': 'Semaine ' + semaines[i].slice(1) + ' : ' + nombre(v, m.euros) + ' ' + m.unite });
        ['mouseenter', 'focus', 'click'].forEach(function (evt) { zone.addEventListener(evt, function () { choisir(i); }); });
        svg.appendChild(zone);
      });
      racine.appendChild(svg);
      choisir(Math.min(etat.semaine, m.valeurs.length - 1));
    }
    dessiner();
  }

  function campagne(racine) {
    // Membres par ville et par rayon (10, 25, 50, 100, 150, 200 km) : valeurs fictives.
    var PALIERS = [10, 25, 50, 100, 150, 200];
    var MEMBRES = { Paris: [1800, 4200, 6900, 9800, 12400, 14900], Lyon: [620, 1350, 2100, 3900, 5600, 7400], Marseille: [520, 1100, 1800, 3000, 4300, 5600],
      Toulouse: [410, 820, 1250, 2100, 3300, 4700], Bordeaux: [380, 760, 1150, 2000, 3200, 4600], Lille: [450, 980, 1700, 3400, 6100, 9800], Nantes: [340, 690, 1050, 2200, 3900, 5800] };
    var ville = racine.querySelector('#tb-ville'), rayon = racine.querySelector('#tb-rayon'), titre = racine.querySelector('#tb-titre'), texte = racine.querySelector('#tb-texte');
    if (!ville || !rayon || !titre || !texte) return;
    function ecrire(cle, valeur) {
      Array.prototype.forEach.call(racine.querySelectorAll('[data-tb="' + cle + '"]'), function (e) { e.textContent = valeur; });
    }
    function calculer() {
      var t = MEMBRES[ville.value] || MEMBRES.Paris;
      var r = Number(rayon.value);
      var i = 0;
      while (i < PALIERS.length - 2 && r > PALIERS[i + 1]) i++;
      var part = Math.min(1, Math.max(0, (r - PALIERS[i]) / (PALIERS[i + 1] - PALIERS[i])));
      var membres = Math.round(t[i] + (t[i + 1] - t[i]) * part);
      var consentants = Math.round(membres * 0.68);
      var joignables = Math.round(consentants * 0.92);
      var arrondi = Math.round(joignables / 50) * 50;
      var assez = arrondi >= 50;
      var ht = Math.max(15, arrondi * 0.04);
      var audience = assez ? 'Environ ' + nombre(arrondi) : 'Moins de 50';
      ecrire('rayon', r); ecrire('ville', ville.value);
      ecrire('audience', audience); ecrire('audience2', audience);
      ecrire('audienceLegende', assez ? 'motards recevront votre notification, dans un rayon de ' + r + ' km autour de ' + ville.value + '.' : 'Zone trop petite : élargissez le rayon.');
      ecrire('membres', nombre(membres)); ecrire('consentants', nombre(consentants)); ecrire('joignables', nombre(joignables));
      ecrire('prixHt', nombre(ht, true)); ecrire('tva', nombre(ht * 0.2, true)); ecrire('prixTtc', nombre(ht * 1.2, true));
      ecrire('titre', titre.value); ecrire('texte', texte.value);
      ecrire('titreCompte', titre.value.length); ecrire('texteCompte', texte.value.length);
      var cercle = racine.querySelector('[data-tb-attr="rayonCercle"]');
      if (cercle) cercle.setAttribute('r', Math.round(18 + (r / 200) * 92));
    }
    [ville, rayon, titre, texte].forEach(function (c) { c.addEventListener('input', calculer); c.addEventListener('change', calculer); });
    calculer();
  }

  Array.prototype.forEach.call(document.querySelectorAll('.tb-graph'), graphique);
  Array.prototype.forEach.call(document.querySelectorAll('[data-tb-campagne]'), campagne);
})();
