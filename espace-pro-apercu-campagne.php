<?php if (!defined('IZR_PRO_OK')) { http_response_code(404); exit; } ?>
<p class="tb-demo" role="note"><strong>Démonstration.</strong> Toutes les valeurs de cette page sont fictives : elles montrent le tableau de bord en préparation, pas des chiffres réels.</p>
<div data-tb-campagne>
<div><div style="font-family: var(--display); font-weight: 600; font-size: .8125rem; letter-spacing: .16em; text-transform: uppercase; color: var(--glow)">Mise en avant</div><h1 style="margin: .25rem 0 0; font-size: 2.5rem; line-height: 1.05; font-weight: 700; letter-spacing: -.02em">Créer une campagne</h1><p style="margin: .5rem 0 0; color: var(--mute); max-width: 45rem">Choisissez une zone : IzenRide vous indique combien de motards recevront votre notification, puis vous payez et l’envoi part. Données d’exemple.</p></div>
<div style="display: flex; flex-wrap: wrap; gap: 1.5rem; align-items: flex-start">
<div style="flex: 999 1 37.5rem; min-width: 0; display: flex; flex-direction: column; gap: 1.5rem">
<section style="background: var(--deck); border: 1px solid var(--line); border-radius: 1rem; padding: 1.5rem">
<h2 style="margin: 0; font-size: 1.25rem; font-weight: 600">1. La zone ciblée</h2>
<div style="display: flex; flex-wrap: wrap; gap: 1.5rem; align-items: center; margin-top: 1rem">
<div style="flex: 1 1 18.75rem; min-width: 0; display: flex; flex-direction: column; gap: 1.125rem">
<div style="display: flex; flex-direction: column; gap: .375rem"><label for="tb-ville" style="font-weight: 600; font-size: .9375rem">Autour de</label><select id="tb-ville" style="min-height: 3rem; padding: 0 .75rem; border-radius: .625rem; border: 1px solid var(--mute); background: var(--asphalt); color: var(--ink)"><option value="Paris" selected>Paris</option><option value="Lyon">Lyon</option><option value="Marseille">Marseille</option><option value="Toulouse">Toulouse</option><option value="Bordeaux">Bordeaux</option><option value="Lille">Lille</option><option value="Nantes">Nantes</option></select></div>
<div style="display: flex; flex-direction: column; gap: .375rem"><label for="tb-rayon" style="display: flex; justify-content: space-between; font-weight: 600; font-size: .9375rem"><span>Rayon</span><span style="font-variant-numeric: tabular-nums"><span data-tb="rayon">50</span> km</span></label><input id="tb-rayon" type="range" min="10" max="200" step="5" value="50" style="width: 100%; height: 2.75rem"><div style="display: flex; justify-content: space-between; font-size: .8125rem; color: var(--mute)"><span>10 km</span><span>200 km</span></div></div>
</div>
<svg viewBox="0 0 240 240" role="img" aria-label="Schéma de la zone : un cercle autour de la ville choisie" style="flex: 0 1 15rem; width: 15rem; max-width: 100%; height: auto">
<circle cx="120" cy="120" r="110" fill="none" stroke="var(--line)" stroke-width="1" stroke-dasharray="3 5"></circle>
<circle cx="120" cy="120" r="41" data-tb-attr="rayonCercle" fill="var(--action)" fill-opacity="0.22" stroke="var(--glow)" stroke-width="2"></circle>
<circle cx="120" cy="120" r="5" fill="var(--ink)"></circle>
<text x="120" y="144" text-anchor="middle" font-size="14" font-weight="600" fill="var(--ink)" data-tb="ville">Paris</text>
</svg>
</div>
<p style="margin: .875rem 0 0; font-size: .8125rem; color: var(--mute)">La zone se calcule à partir de la ville que chaque membre a indiquée dans son profil, jamais de sa position en direct.</p>
</section>
<section style="background: var(--deck); border: 1px solid var(--line); border-radius: 1rem; padding: 1.5rem">
<h2 style="margin: 0; font-size: 1.25rem; font-weight: 600">2. Votre message</h2>
<div style="display: flex; flex-direction: column; gap: 1rem; margin-top: 1rem">
<div style="display: flex; flex-direction: column; gap: .375rem"><label for="tb-titre" style="display: flex; justify-content: space-between; font-weight: 600; font-size: .9375rem"><span>Titre</span><span style="font-weight: 400; color: var(--mute); font-variant-numeric: tabular-nums"><span data-tb="titreCompte">30</span> / 50</span></label><input id="tb-titre" type="text" maxlength="50" value="−15 % sur l’équipement d’hiver" style="min-height: 3rem; padding: 0 .75rem; border-radius: .625rem; border: 1px solid var(--mute); background: var(--asphalt); color: var(--ink)"></div>
<div style="display: flex; flex-direction: column; gap: .375rem"><label for="tb-texte" style="display: flex; justify-content: space-between; font-weight: 600; font-size: .9375rem"><span>Texte</span><span style="font-weight: 400; color: var(--mute); font-variant-numeric: tabular-nums"><span data-tb="texteCompte">94</span> / 120</span></label><textarea id="tb-texte" rows="3" maxlength="120" style="padding: .75rem; border-radius: .625rem; border: 1px solid var(--mute); background: var(--asphalt); color: var(--ink); resize: vertical">Jusqu’à dimanche dans votre magasin Enseigne Démo de Paris. Présentez l’application en caisse.</textarea></div>
<div style="display: flex; flex-wrap: wrap; gap: 1rem">
<div style="flex: 1 1 15rem; display: flex; flex-direction: column; gap: .375rem"><label for="lien" style="font-weight: 600; font-size: .9375rem">La notification ouvre</label><select id="lien" style="min-height: 3rem; padding: 0 .75rem; border-radius: .625rem; border: 1px solid var(--mute); background: var(--asphalt); color: var(--ink)"><option>La page de votre enseigne</option><option>Un magasin</option><option>Une annonce</option></select></div>
<div style="flex: 1 1 15rem; display: flex; flex-direction: column; gap: .375rem"><label for="envoi" style="font-weight: 600; font-size: .9375rem">Envoi</label><select id="envoi" style="min-height: 3rem; padding: 0 .75rem; border-radius: .625rem; border: 1px solid var(--mute); background: var(--asphalt); color: var(--ink)"><option>Dès la validation par IzenRide</option><option>Samedi 19 décembre, 10 h</option><option>Choisir une date</option></select></div>
</div>
</div>
<p style="margin: .875rem 0 0; font-size: .8125rem; color: var(--mute)">Chaque campagne est relue par IzenRide avant l’envoi. Un membre reçoit au plus une notification partenaire par semaine.</p>
</section>
<section style="background: var(--deck); border: 1px solid var(--line); border-radius: 1rem; padding: 1.5rem"><h2 style="margin: 0; font-size: 1.25rem; font-weight: 600">Vos campagnes</h2><p style="margin: .25rem 0 0; font-size: .875rem; color: var(--mute)">Ce que chaque campagne a touché et ce qu’elle a coûté.</p><div style="overflow-x: auto; margin-top: .75rem"><table class="t" style="min-width: 40rem"><thead><tr><th scope="col" style="width: 28%; text-align: left">Campagne</th><th scope="col" style="width: 18%; text-align: left">Zone</th><th scope="col" style="width: 14%; text-align: right">Motards ciblés</th><th scope="col" style="width: 14%; text-align: right">Ouvertures</th><th scope="col" style="width: 12%; text-align: right">Coût TTC</th><th scope="col" style="width: 14%; text-align: right">État</th></tr></thead><tbody><tr><th scope="row" style="text-align: left; font-weight: 600">−15 % sur l’équipement d’hiver</th><td style="text-align: left">Paris, 50 km</td><td style="text-align: right">4 300</td><td style="text-align: right"><br></td><td style="text-align: right">206,40 €</td><td style="text-align: right"><span style="display: inline-block; padding: 2px .625rem; border-radius: 999px; font-size: .8125rem; font-weight: 600; border: 1px solid var(--glow); color: var(--trail)">En validation</span></td></tr><tr><th scope="row" style="text-align: left; font-weight: 600">Arrivage de casques</th><td style="text-align: left">Toulouse, 25 km</td><td style="text-align: right">500</td><td style="text-align: right">58 · 11,6 %</td><td style="text-align: right">24,00 €</td><td style="text-align: right"><span style="display: inline-block; padding: 2px .625rem; border-radius: 999px; font-size: .8125rem; font-weight: 600; border: 1px solid var(--glow); background: var(--action); border-color: var(--action); color: #fff">Envoyée</span></td></tr><tr><th scope="row" style="text-align: left; font-weight: 600">Portes ouvertes d’hiver</th><td style="text-align: left">Lyon, 50 km</td><td style="text-align: right">1 300</td><td style="text-align: right">153 · 11,8 %</td><td style="text-align: right">62,40 €</td><td style="text-align: right"><span style="display: inline-block; padding: 2px .625rem; border-radius: 999px; font-size: .8125rem; font-weight: 600; border: 1px solid var(--glow); background: var(--action); border-color: var(--action); color: #fff">Envoyée</span></td></tr></tbody></table></div></section>
</div>
<aside style="flex: 1 1 22.5rem; min-width: 0; display: flex; flex-direction: column; gap: 1.5rem">
<section aria-live="polite" style="background: var(--deck); border: 1px solid var(--signal); border-radius: 1rem; padding: 1.5rem">
<div style="font-family: var(--display); font-weight: 600; font-size: .8125rem; letter-spacing: .14em; text-transform: uppercase; color: var(--glow)">Audience estimée</div>
<p style="margin: .5rem 0 0; font-size: 2.75rem; font-weight: 700; line-height: 1.05; letter-spacing: -.02em; font-variant-numeric: tabular-nums" data-tb="audience">Environ 4 300</p>
<p style="margin: .25rem 0 0; color: var(--mute)" data-tb="audienceLegende">motards recevront votre notification, dans un rayon de 50 km autour de Paris.</p>
<ul style="list-style: none; margin: 1rem 0 0; padding: 0; display: flex; flex-direction: column">
<li style="display: flex; justify-content: space-between; gap: .75rem; padding: .625rem 0; border-bottom: 1px solid var(--line)"><span>Membres dans la zone</span><span style="font-weight: 600; font-variant-numeric: tabular-nums" data-tb="membres">6 900</span></li>
<li style="display: flex; justify-content: space-between; gap: .75rem; padding: .625rem 0; border-bottom: 1px solid var(--line)"><span>Ont accepté les offres des partenaires</span><span style="font-weight: 600; font-variant-numeric: tabular-nums" data-tb="consentants">4 692</span></li>
<li style="display: flex; justify-content: space-between; gap: .75rem; padding: .625rem 0"><span>Notifications activées sur leur téléphone</span><span style="font-weight: 600; font-variant-numeric: tabular-nums" data-tb="joignables">4 317</span></li>
</ul>
<p style="margin: .75rem 0 0; font-size: .8125rem; color: var(--mute)">Chiffre arrondi pour protéger les membres. En dessous de 50 motards, la zone est trop petite pour être ciblée.</p>
</section>
<section style="background: var(--deck); border: 1px solid var(--line); border-radius: 1rem; padding: 1.5rem">
<h2 style="margin: 0; font-size: 1.25rem; font-weight: 600">Aperçu sur le téléphone</h2>
<div style="margin-top: .875rem; padding: .875rem 1rem; border-radius: 1rem; background: var(--asphalt); border: 1px solid var(--line); display: flex; gap: .75rem">
<span aria-hidden="true" style="flex: none; width: 2.25rem; height: 2.25rem; border-radius: .5625rem; background: var(--action); display: grid; place-items: center; font-weight: 700; font-size: .8125rem">IR</span>
<div style="min-width: 0"><div style="display: flex; justify-content: space-between; gap: .75rem; font-size: .8125rem; color: var(--mute)"><span>IzenRide · Offre partenaire</span><span>maintenant</span></div><div style="font-weight: 600; overflow-wrap: anywhere" data-tb="titre">−15 % sur l’équipement d’hiver</div><div style="font-size: .9375rem; color: var(--ink); overflow-wrap: anywhere" data-tb="texte">Jusqu’à dimanche dans votre magasin Enseigne Démo de Paris. Présentez l’application en caisse.</div></div>
</div>
</section>
<section style="background: var(--deck); border: 1px solid var(--line); border-radius: 1rem; padding: 1.5rem">
<h2 style="margin: 0; font-size: 1.25rem; font-weight: 600">Prix de la campagne</h2>
<ul style="list-style: none; margin: .75rem 0 0; padding: 0; display: flex; flex-direction: column">
<li style="display: flex; justify-content: space-between; gap: .75rem; padding: .625rem 0; border-bottom: 1px solid var(--line)"><span><span data-tb="audience2">Environ 4 300</span> × 0,04 €<span style="display: block; font-size: .8125rem; color: var(--mute)">Tarif d’exemple, à fixer par IzenRide</span></span><span style="font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap" data-tb="prixHt">172,00 €</span></li>
<li style="display: flex; justify-content: space-between; gap: .75rem; padding: .625rem 0; border-bottom: 1px solid var(--line)"><span>TVA 20 %</span><span style="font-weight: 600; font-variant-numeric: tabular-nums" data-tb="tva">34,40 €</span></li>
<li style="display: flex; justify-content: space-between; gap: .75rem; padding: .75rem 0 0; font-size: 1.25rem; font-weight: 700"><span>Total TTC</span><span style="font-variant-numeric: tabular-nums" data-tb="prixTtc">206,40 €</span></li>
</ul>
<button type="button" disabled title="Démonstration : aucun paiement" style="width: 100%; min-height: 3rem; opacity: .6; cursor: not-allowed; margin-top: 1rem; border: 0; border-radius: .625rem; background: var(--action); color: #fff; font-weight: 600; font-size: 1rem">Payer et envoyer en validation</button>
<p style="margin: .625rem 0 0; font-size: .8125rem; color: var(--mute)">Vous ne payez que si la campagne est validée. Budget publicité disponible : 420,00 €.</p>
</section>
</aside>
</div>
</div>
