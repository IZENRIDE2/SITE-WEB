/* IzenRide – décoration de fin d'année
   S'active seule du 1er décembre au 6 janvier (date du visiteur) et revient chaque année.
   Test hors saison : ajouter ?noel=1 à l'adresse ; ?noel=0 la coupe.
   « Réduire les animations » : décor fixe, sans neige ni scintillement.
   Le bouton en bas à gauche arrête ou relance les animations (WCAG 2.2.2).
   Couleurs : classes de noel.css, elles-mêmes reliées aux variables de la charte. */
(function () {
  "use strict";
  var now = new Date(), M = now.getMonth(), D = now.getDate();
  var force = /[?&]noel=([01])(?:&|$)/.exec(location.search);
  if (!(force ? force[1] === "1" : (M === 11 || (M === 0 && D <= 6)))) return;

  var doc = document, root = doc.documentElement;
  var reduce = matchMedia("(prefers-reduced-motion: reduce)").matches;
  var saison = M === 0 ? now.getFullYear() - 1 : now.getFullYear();
  function lire(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function ecrire(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* stockage indisponible */ } }
  function f1(n) { return (Math.round(n * 10) / 10).toString(); }
  function attendre(fn, ms) { var t; return function () { clearTimeout(t); t = setTimeout(fn, ms); }; }

  var anim = !reduce && lire("izr-noel-animations") !== "off";
  root.classList.add("noel");
  if (!anim) root.classList.add("noel-pause");
  var COUL = ["sig", "glow", "trail", "ink"];

  /* ---------- Dégradés partagés ---------- */
  function halo(id, cls) {
    return '<radialGradient id="' + id + '"><stop offset="0" class="' + cls + '" stop-opacity=".8"/>' +
      '<stop offset=".45" class="' + cls + '" stop-opacity=".24"/><stop offset="1" class="' + cls + '" stop-opacity="0"/></radialGradient>';
  }
  doc.body.insertAdjacentHTML("afterbegin",
    '<svg class="noel-defs" aria-hidden="true" focusable="false"><defs>' +
    halo("noel-h-sig", "st-sig") + halo("noel-h-glow", "st-glow") + halo("noel-h-trail", "st-trail") + halo("noel-h-ink", "st-ink") +
    '<radialGradient id="noel-b-bleu" cx="34%" cy="30%" r="78%"><stop offset="0" class="st-trail"/><stop offset=".36" class="st-sig"/>' +
    '<stop offset=".78" class="st-action"/><stop offset="1" class="st-night"/></radialGradient>' +
    '<radialGradient id="noel-b-argent" cx="34%" cy="30%" r="78%"><stop offset="0" class="st-ink"/><stop offset=".5" class="st-mute"/>' +
    '<stop offset="1" class="st-strong"/></radialGradient>' +
    '<linearGradient id="noel-metal" x1="0" x2="0" y1="0" y2="1"><stop offset="0" class="st-metal1"/><stop offset=".55" class="st-metal2"/>' +
    '<stop offset="1" class="st-metal3"/></linearGradient></defs></svg>');

  /* Flocon à six branches (pour les boules et l'icône du bouton) */
  function flocon(cx, cy, R) {
    var d = "";
    for (var k = 0; k < 6; k++) {
      var a = k * Math.PI / 3 - Math.PI / 2, c = Math.cos(a), s = Math.sin(a);
      var bx = cx + R * .62 * c, by = cy + R * .62 * s, b = R * .3;
      d += "M" + f1(cx) + " " + f1(cy) + "L" + f1(cx + R * c) + " " + f1(cy + R * s) +
        "M" + f1(bx) + " " + f1(by) + "L" + f1(bx + b * Math.cos(a + .8)) + " " + f1(by + b * Math.sin(a + .8)) +
        "M" + f1(bx) + " " + f1(by) + "L" + f1(bx + b * Math.cos(a - .8)) + " " + f1(by + b * Math.sin(a - .8));
    }
    return d;
  }

  /* ---------- Guirlande lumineuse et boules, accrochées à l'en-tête ---------- */
  var tete = doc.querySelector("header.top");
  if (tete) {
    var gar = doc.createElement("div"), bou = doc.createElement("div"), largeur = 0;
    gar.className = "noel-guirlande"; bou.className = "noel-boules";
    gar.setAttribute("aria-hidden", "true"); bou.setAttribute("aria-hidden", "true");
    tete.appendChild(gar); tete.appendChild(bou);

    /* Hasard reproductible : la même largeur d'écran donne toujours la même guirlande */
    var alea = function (graine) {
      return function () {
        graine = graine + 0x6D2B79F5 | 0;
        var t = Math.imul(graine ^ graine >>> 15, 1 | graine);
        t = t + Math.imul(t ^ t >>> 7, 61 | t) ^ t;
        return ((t ^ t >>> 14) >>> 0) / 4294967296;
      };
    };
    /* Points d'accroche irréguliers, puis courbes qui pendent plus ou moins */
    var cable = function (W, r, pasMin, pasMax, y0, flottement, creuxMin, creuxMax) {
      var a = [], x = -r() * pasMin;
      for (;;) { a.push([x, y0 + (r() - .5) * flottement]); if (x > W + 10) break; x += pasMin + r() * (pasMax - pasMin); }
      var d = "M" + f1(a[0][0]) + " " + f1(a[0][1]), segs = [];
      for (var i = 0; i < a.length - 1; i++) {
        var p = a[i], q = a[i + 1], portee = q[0] - p[0], creux = creuxMin + r() * (creuxMax - creuxMin);
        var cx = (p[0] + q[0]) / 2 + (r() - .5) * portee * .14, cy = (p[1] + q[1]) / 2 + 2 * creux;
        d += " Q" + f1(cx) + " " + f1(cy) + " " + f1(q[0]) + " " + f1(q[1]);
        segs.push([p[0], p[1], cx, cy, q[0], q[1]]);
      }
      return { d: d, segs: segs };
    };
    var surCourbe = function (s, t) {
      var u = 1 - t;
      return [u * u * s[0] + 2 * u * t * s[2] + t * t * s[4], u * u * s[1] + 2 * u * t * s[3] + t * t * s[5]];
    };
    var led = function (x, y, rayon, bleu, halo, doux, r) {
      var cls = bleu ? "trail" : "ink", tw = r() < .24;
      return (halo ? '<circle cx="' + f1(x) + '" cy="' + f1(y) + '" r="' + f1(rayon * 3.2) + '" fill="url(#noel-h-' + cls + ')" opacity="' + halo + '"/>' : "") +
        '<circle cx="' + f1(x) + '" cy="' + f1(y) + '" r="' + f1(rayon) + '" class="nf-' + cls + (tw ? ' noel-scintille' : '') + '"' +
        (tw ? ' style="--d:' + f1(1.6 + r() * 2.4) + 's;--t:-' + f1(r() * 4) + 's"' : '') + (doux ? ' opacity="' + doux + '"' : '') + '/>';
    };

    /* Fil de micro-LED : deux brins fins, drapés de façon irrégulière */
    var microLed = function (W, r) {
      var out = "", brins = [[150, 230, 3, 4, 5, 11, .5], [120, 190, 1, 3, 8, 17, 1]];
      brins.forEach(function (b, n) {
        var c = cable(W, r, b[0], b[1], b[2], b[3], b[4], b[5]), arriere = n === 0;
        out += '<path class="noel-fil-fin" d="' + c.d + '"' + (arriere ? ' opacity=".55"' : '') + '/>';
        c.segs.forEach(function (s) {
          var nb = Math.max(2, Math.round((s[4] - s[0]) / (arriere ? 19 : 15)));
          for (var i = 0; i < nb; i++) {
            var p = surCourbe(s, (i + .5 + (r() - .5) * .55) / nb);
            if (p[0] < -6 || p[0] > W + 6) continue;
            out += led(p[0], p[1] + .8, (arriere ? 1.05 : 1.35) + r() * (arriere ? .45 : .7), r() < .2, arriere ? .3 : .55, arriere ? .7 : 0, r);
          }
        });
      });
      return out;
    };

    var guirlande = function () {
      var W = Math.round(tete.getBoundingClientRect().width);
      if (!W || W === largeur) return;
      largeur = W;
      gar.innerHTML = '<svg width="' + W + '" height="44" viewBox="0 0 ' + W + ' 44">' + microLed(W, alea(20261201)) + '</svg>';
      boules(W);
    };

    /* Boules : seulement dans les marges latérales, quand il y a la place */
    var boules = function (W) {
      var html = "";
      if (W >= 1180) {
        var marge = Math.max(0, (W - 1240) / 2) + Math.min(44, Math.max(16, W * .04)), droite = 0;
        [].forEach.call(doc.querySelectorAll(".gps-ui .g-top, .gps-ui .g-side, .sim-tag"), function (el) {
          var r = el.getBoundingClientRect(); if (r.width) droite = Math.max(droite, r.right);
        });
        var libre = { 1: marge, "-1": droite ? Math.min(marge, W - droite) : marge };
        var modeles = [{ l: 58, r: 15, c: "bleu" }, { l: 122, r: 19, c: "argent" }, { l: 86, r: 13, c: "bleu" }, { l: 40, r: 17, c: "argent" }];
        [1, -1].forEach(function (cote) {
          var x = 10;
          modeles.forEach(function (m, i) {
            var cx = x + m.r;
            if (cx + m.r + 10 > libre[cote]) return;
            x = cx + m.r + 12;
            var w = 2 * m.r + 8, h = m.l + 2 * m.r + 14, c = w / 2, cy = m.l + 7 + m.r;
            var px = cote > 0 ? cx : W - cx;
            html += '<div class="noel-boule" style="left:' + f1(px - c) + 'px;--d:' + f1(4.6 + i * .8) + 's;--t:-' + f1(i * 1.3 + (cote < 0 ? .7 : 0)) + 's">' +
              '<svg width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '">' +
              '<line x1="' + c + '" y1="0" x2="' + c + '" y2="' + (m.l + 1) + '" class="noel-ficelle"/>' +
              '<circle cx="' + c + '" cy="' + f1(cy) + '" r="' + (m.r + 12) + '" fill="url(#noel-h-' + (m.c === "bleu" ? "sig" : "ink") + ')" opacity=".5"/>' +
              '<rect x="' + f1(c - 4) + '" y="' + m.l + '" width="8" height="8" rx="1.5" fill="url(#noel-metal)"/>' +
              '<circle cx="' + c + '" cy="' + f1(cy) + '" r="' + m.r + '" fill="url(#noel-b-' + m.c + ')"/>' +
              '<path d="' + flocon(c, cy, m.r * .56) + '" class="noel-flocon"/>' +
              '<ellipse cx="' + f1(c - m.r * .4) + '" cy="' + f1(cy - m.r * .45) + '" rx="' + f1(m.r * .27) + '" ry="' + f1(m.r * .15) + '"' +
              ' class="nf-ink" opacity=".55" transform="rotate(-35 ' + f1(c - m.r * .4) + ' ' + f1(cy - m.r * .45) + ')"/></svg></div>';
          });
        });
      }
      bou.innerHTML = html;
    };

    guirlande();
    addEventListener("resize", attendre(guirlande, 150));
  }

  /* ---------- Paysage d'hiver au-dessus du pied de page ---------- */
  var pied = doc.querySelector("body > footer") || doc.querySelector("footer"), scene = null;
  if (pied) {
    var ROUTE = "M-20 196 C 180 188, 300 170, 470 176 S 760 196, 930 186 S 1230 168, 1460 180";
    var CRETE = "M0 190 C 120 182, 220 198, 360 194 S 600 188, 720 196 S 980 204, 1120 194 S 1340 184, 1440 192";
    var MONTS = [[0, 140], [90, 96], [170, 128], [265, 78], [365, 124], [455, 92], [545, 134], [650, 84], [740, 122],
      [845, 74], [945, 126], [1040, 98], [1130, 132], [1235, 88], [1330, 128], [1440, 104]];
    var s = "";
    /* ciel : étoiles et lune */
    for (var e = 0; e < 40; e++) {
      var ex = (e * 389 + 61) % 1440, ey = 10 + (e * 151) % 96;
      if (Math.abs(ex - 1180) < 70 && ey < 100) continue;
      var tw = e % 3 === 0;
      s += '<circle cx="' + ex + '" cy="' + ey + '" r="' + (e % 4 === 0 ? 1.4 : f1(.8 + (e % 3) * .2)) + '" class="' + (e % 5 === 0 ? "nf-trail" : "nf-ink") +
        (tw ? ' noel-etoile" style="--d:' + f1(2.2 + e % 4 * .6) + 's;--t:-' + f1(e % 7 * .4) + 's' : '') + '" opacity="' + f1(.35 + (e % 5) * .12) + '"/>';
    }
    s += '<circle cx="1180" cy="46" r="54" fill="url(#noel-h-trail)" opacity=".45"/><circle cx="1180" cy="46" r="16" class="nf-trail"/>' +
      '<circle cx="1188" cy="40" r="14" class="nf-night"/>';
    /* montagnes enneigées */
    s += '<path d="M' + MONTS.map(function (p) { return p.join(" "); }).join(" L") + ' L1440 210 L0 210 Z" class="nf-mont"/>';
    for (var i = 1; i < MONTS.length - 1; i++) {
      var p = MONTS[i], a = MONTS[i - 1], b = MONTS[i + 1];
      if (p[1] < a[1] && p[1] < b[1]) {
        var l = [p[0] + (a[0] - p[0]) * .3, p[1] + (a[1] - p[1]) * .3], r = [p[0] + (b[0] - p[0]) * .3, p[1] + (b[1] - p[1]) * .3];
        var bas = Math.max(l[1], r[1]);
        s += '<path d="M' + f1(l[0]) + ' ' + f1(l[1]) + ' L' + p[0] + ' ' + p[1] + ' L' + f1(r[0]) + ' ' + f1(r[1]) +
          ' L' + f1(p[0] + (r[0] - p[0]) * .5) + ' ' + f1(bas - 2) + ' L' + p[0] + ' ' + f1(bas + 3) +
          ' L' + f1(p[0] + (l[0] - p[0]) * .5) + ' ' + f1(bas - 3) + ' Z" class="nf-ink" opacity=".86"/>';
      }
    }
    /* collines, route et phare d'une moto qui rentre pour les fêtes */
    var COLLINE = "M0 210 L0 168 C 140 150, 260 176, 400 164 S 640 142, 800 158 S 1060 180, 1200 160 S 1380 148, 1440 158 L1440 210 Z";
    s += '<path d="' + COLLINE + '" class="nf-ink" opacity=".5"/><path d="' + COLLINE + '" class="nf-raised" transform="translate(0 5)"/>' +
      '<path d="' + ROUTE + '" class="noel-route"/><path d="' + ROUTE + '" class="noel-ligne"/>' +
      '<g><circle r="14" fill="url(#noel-h-glow)"/><circle r="2.6" class="nf-ink"/>' +
      (reduce ? '<animateMotion dur="1s" fill="freeze" keyPoints=".38;.38" keyTimes="0;1" calcMode="linear" path="' + ROUTE + '"/>'
        : '<animateMotion dur="22s" begin="-6s" repeatCount="indefinite" rotate="auto" path="' + ROUTE + '"/>') + '</g>';
    /* sapins */
    var k2 = 0;
    var sapin = function (x, base, h, etoile) {
      var t = "", tw = Math.max(4, h * .08), th = h * .1, n = 3;
      t += '<rect x="' + f1(x - tw / 2) + '" y="' + f1(base - th) + '" width="' + f1(tw) + '" height="' + f1(th) + '" class="nf-strong"/>';
      for (var i = n - 1; i >= 0; i--) {
        var haut = base - h + i * h * .24, bas = Math.min(haut + h * .42 + i * h * .05, base - th * .6), demi = h * (.2 + i * .09);
        t += '<path d="M' + x + ' ' + f1(haut) + ' L' + f1(x + demi) + ' ' + f1(bas) + ' L' + f1(x - demi) + ' ' + f1(bas) + ' Z" class="nf-sapin"/>' +
          '<path d="M' + f1(x - demi * .45) + ' ' + f1(haut + (bas - haut) * .45) + ' L' + x + ' ' + f1(haut) + ' L' + f1(x + demi * .45) + ' ' + f1(haut + (bas - haut) * .45) + '" class="noel-neige-branche"/>' +
          '<path d="M' + f1(x - demi + 3) + ' ' + f1(bas - 1) + ' L' + f1(x + demi - 3) + ' ' + f1(bas - 1) + '" class="noel-neige-branche" opacity=".45"/>';
        for (var j = -1; j <= 1; j++) {
          var col = COUL[k2 % 4];
          t += '<circle cx="' + f1(x + j * demi * .52) + '" cy="' + f1(bas - 4 - (j === 0 ? (bas - haut) * .35 : 0)) + '" r="' + f1(Math.max(1.4, h * .022)) + '"' +
            ' class="nf-' + col + ' noel-lumiere" style="--d:' + f1(2 + (k2 * 41 % 17) / 10) + 's;--t:-' + f1((k2 * 29 % 23) / 10) + 's"/>';
          k2++;
        }
      }
      if (etoile) {
        var sy = base - h - 9, pts = [];
        for (var q = 0; q < 10; q++) {
          var ang = -Math.PI / 2 + q * Math.PI / 5, rr = q % 2 ? 4.4 : 10.5;
          pts.push(f1(x + rr * Math.cos(ang)) + " " + f1(sy + rr * Math.sin(ang)));
        }
        t += '<circle cx="' + x + '" cy="' + f1(sy) + '" r="30" fill="url(#noel-h-glow)" class="noel-etoile" style="--d:3.6s"/>' +
          '<path d="M' + pts.join(" L") + ' Z" class="nf-glow"/>';
      }
      return t;
    };
    s += sapin(520, 166, 52) + sapin(560, 162, 38) + sapin(880, 178, 44);
    s += '<path d="' + CRETE + ' L1440 210 L0 210 Z" class="nf-ink" opacity=".9"/><path d="' + CRETE + ' L1440 216 L0 216 Z" class="nf-raised" transform="translate(0 7)"/>';
    s += sapin(62, 190, 74) + sapin(108, 192, 98) + sapin(152, 190, 60) + sapin(1010, 200, 122, true) +
      sapin(1292, 188, 66) + sapin(1338, 186, 92) + sapin(1386, 189, 62);

    var pay = doc.createElement("div");
    pay.className = "noel-paysage"; pay.setAttribute("aria-hidden", "true");
    pay.innerHTML = '<svg viewBox="0 0 1440 210" preserveAspectRatio="xMidYMax slice" focusable="false">' + s + '</svg>';
    pied.parentNode.insertBefore(pay, pied);
    scene = pay.firstChild;
  }

  /* ---------- Neige ---------- */
  var cv = null, ctx = null, W = 0, H = 0, flocons = [], dernier = 0, actif = false, raf = 0, BLANC = "", BLEU = "", SP_BLANC = null, SP_BLEU = null;
  /* flocon pré-dessiné : cœur plein, bord fondu */
  function sprite(couleur) {
    var c = doc.createElement("canvas"); c.width = c.height = 32;
    var g = c.getContext("2d"), rg = g.createRadialGradient(16, 16, 0, 16, 16, 16);
    var m = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(couleur), fin = m ?
      "rgba(" + parseInt(m[1], 16) + "," + parseInt(m[2], 16) + "," + parseInt(m[3], 16) + ",0)" : "rgba(255,255,255,0)";
    rg.addColorStop(0, couleur); rg.addColorStop(.42, couleur); rg.addColorStop(1, fin);   /* même teinte, sans frange grise */
    g.globalAlpha = 1; g.fillStyle = rg; g.beginPath(); g.arc(16, 16, 16, 0, 6.2832); g.fill();
    return c;
  }
  function nouveau(partout) {
    var gros = Math.random() > .9;
    return {
      x: Math.random() * W, y: partout ? Math.random() * H : -8,
      r: gros ? 2.4 + Math.random() * 1.8 : .7 + Math.random() * 1.5,
      v: gros ? .55 + Math.random() * .5 : .35 + Math.random() * .8,
      o: Math.random() * 6.283, a: gros ? .32 + Math.random() * .25 : .5 + Math.random() * .45, b: Math.random() < .3
    };
  }
  function dimensionner() {
    var dpr = Math.min(window.devicePixelRatio || 1, 1.5);
    W = innerWidth; H = innerHeight;
    cv.width = Math.round(W * dpr); cv.height = Math.round(H * dpr); ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    var n = Math.round(Math.min(W < 700 ? 70 : 170, W * H / 9000));
    while (flocons.length < n) flocons.push(nouveau(true));
    flocons.length = n;
  }
  function boucle(t) {
    if (!actif) return;
    raf = requestAnimationFrame(boucle);
    if (doc.hidden || t - dernier < 33) return;
    var dt = Math.min(3, (t - dernier) / 16.7); dernier = t;
    ctx.clearRect(0, 0, W, H);
    for (var i = 0; i < flocons.length; i++) {
      var fl = flocons[i];
      fl.y += fl.v * dt; fl.x += (Math.sin(t / 1400 + fl.o) * .35 + .12) * dt;
      if (fl.y > H + 8) { fl = flocons[i] = nouveau(false); }
      if (fl.x > W + 8) fl.x = -8; else if (fl.x < -8) fl.x = W + 8;
      var R = fl.r * 2.2;
      ctx.globalAlpha = fl.a; ctx.drawImage(fl.b ? SP_BLEU : SP_BLANC, fl.x - R, fl.y - R, R * 2, R * 2);
    }
  }
  function demarrer() {
    if (reduce) return;
    if (!cv) {
      cv = doc.createElement("canvas"); cv.className = "noel-neige"; cv.setAttribute("aria-hidden", "true");
      doc.body.appendChild(cv); ctx = cv.getContext("2d");
      var css = getComputedStyle(root);
      BLANC = css.getPropertyValue("--ink").trim() || "white"; BLEU = css.getPropertyValue("--trail").trim() || BLANC;
      SP_BLANC = sprite(BLANC); SP_BLEU = sprite(BLEU);
      dimensionner(); addEventListener("resize", attendre(dimensionner, 200));
    }
    if (!actif) { actif = true; dernier = performance.now(); raf = requestAnimationFrame(boucle); }
    if (scene && scene.unpauseAnimations) scene.unpauseAnimations();
  }
  function arreter() {
    actif = false; cancelAnimationFrame(raf);
    if (ctx) ctx.clearRect(0, 0, W, H);
    if (scene && scene.pauseAnimations) scene.pauseAnimations();
  }

  /* ---------- Carte de vœux et bouton des animations ---------- */
  var ICONE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="' + flocon(12, 12, 10) + '"/></svg>';
  var coin = doc.createElement("aside"), html = "";
  coin.className = "noel-coin"; coin.setAttribute("aria-label", "Fêtes de fin d'année");
  var dejaVue = false;
  try { dejaVue = sessionStorage.getItem("izr-noel-carte-vue") === "1"; sessionStorage.setItem("izr-noel-carte-vue", "1"); } catch (e) { /* stockage indisponible */ }
  if (lire("izr-noel-carte") !== String(saison) && !dejaVue) {
    html += '<div class="noel-carte"><b>' + ICONE + 'Joyeuses fêtes</b><p>Belles fêtes et belles routes en ' + (saison + 1) + ', de la part de toute l\'équipe IzenRide.</p>' +
      '<p class="noel-astuce">Par temps froid, <a href="securite-moto.html#partage">partagez votre trajet</a> avec un proche.</p>' +
      '<button type="button" class="noel-fermer" aria-label="Fermer le message de fin d\'année"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div>';
  }
  if (!reduce) html += '<button type="button" class="noel-bouton" aria-pressed="' + anim + '" aria-label="Animations de Noël">' + ICONE + '</button>';
  if (html) {
    coin.innerHTML = html;
    doc.body.appendChild(coin);
    var fermer = coin.querySelector(".noel-fermer"), bouton = coin.querySelector(".noel-bouton");
    if (fermer) fermer.addEventListener("click", function () {
      var carte = fermer.parentNode; carte.parentNode.removeChild(carte);
      ecrire("izr-noel-carte", String(saison));
      if (bouton) bouton.focus(); else if (coin.parentNode) coin.parentNode.removeChild(coin);
    });
    var carteEl = coin.querySelector(".noel-carte");
    if (carteEl) {
      var effacer = function () {
        if (scrollY < 600 || !carteEl.parentNode) return;
        removeEventListener("scroll", effacer);
        if (carteEl.contains(doc.activeElement) && bouton) bouton.focus();
        carteEl.parentNode.removeChild(carteEl);
        if (!bouton && coin.parentNode) coin.parentNode.removeChild(coin);
      };
      addEventListener("scroll", effacer, { passive: true });
    }
    if (bouton) bouton.addEventListener("click", function () {
      anim = !anim;
      bouton.setAttribute("aria-pressed", String(anim));
      root.classList.toggle("noel-pause", !anim);
      ecrire("izr-noel-animations", anim ? "on" : "off");
      if (anim) demarrer(); else arreter();
    });
  }

  if (anim) demarrer(); else if (scene && scene.pauseAnimations) scene.pauseAnimations();
})();
