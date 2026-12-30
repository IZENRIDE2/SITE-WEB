<?php
/**
 * Les vendeurs en magasin et leur code vendeur.
 *
 * Un vendeur d'un magasin partenaire reçoit, à la fin de sa formation, un code personnel de six caractères.
 * Le client le saisit au moment de choisir son forfait (qr.php) : la vente est alors rattachée au vendeur,
 * en plus de son magasin, et sa rétrocommission se calcule sur les paiements réellement encaissés.
 *
 * Ne pas confondre avec les « vendeurs de la marketplace » (espace-pro-lib.php, izr_vendeurs_*) : ceux-là
 * sont des marques qui ont un compte dans l'espace pro. D'où le nom interne « conseiller » pour celui-ci.
 *
 * Le fichier porte des données personnelles (nom, adresse e-mail) : il vit au-dessus du dossier du site,
 * n'est jamais servi, et n'entre dans aucun journal. La base des ventes ne retient que le code.
 */

if (!defined('IZR_PRO')) {
    http_response_code(404);
    exit;
}

/** Sans 0, O, 1, I ni L : un code se dicte au comptoir et se recopie sur un téléphone. */
const IZR_CODE_VENDEUR_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
const IZR_CODE_VENDEUR_LONGUEUR = 6;

function izr_fichier_conseillers(): string
{
    return dirname(__DIR__) . '/espace-pro-conseillers.json';
}

/** Met un code saisi sous sa forme de référence : majuscules, sans espace ni tiret. '' s'il n'a pas la forme d'un code. */
function izr_code_vendeur_propre(string $saisie): string
{
    $code = strtoupper((string) preg_replace('/[\s.\-_]+/', '', $saisie));
    return preg_match('/^[' . IZR_CODE_VENDEUR_ALPHABET . ']{' . IZR_CODE_VENDEUR_LONGUEUR . '}$/', $code) === 1 ? $code : '';
}

/** Tous les vendeurs en magasin : code => ['magasin', 'nom', 'email', 'cree', 'actif', 'source']. */
function izr_conseillers_lire(): array
{
    $brut = @file_get_contents(izr_fichier_conseillers());
    $d = is_string($brut) ? json_decode($brut, true) : null;
    $annuaire = izr_annuaire();
    $tous = [];
    foreach (is_array($d) ? $d : [] as $code => $v) {
        if (is_string($code) && izr_code_vendeur_propre($code) === $code && is_array($v) && isset($annuaire[$v['magasin'] ?? '']) && $annuaire[$v['magasin']]['type'] === 'magasin') {
            $tous[$code] = ['magasin' => (string) $v['magasin'], 'nom' => (string) ($v['nom'] ?? ''), 'email' => (string) ($v['email'] ?? ''),
                'cree' => (int) ($v['cree'] ?? 0), 'actif' => ($v['actif'] ?? true) !== false, 'source' => (string) ($v['source'] ?? 'console')];
        }
    }
    return $tous;
}

function izr_conseillers_modifier(callable $modifier): bool
{
    $fichier = izr_fichier_conseillers();
    $verrou = @fopen($fichier . '.verrou', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        return false;
    }
    try {
        $brut = @file_get_contents($fichier);
        $tous = is_string($brut) ? json_decode($brut, true) : [];
        $tous = is_array($tous) ? $tous : [];
        $modifier($tous);
        $json = json_encode($tous, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false || @file_put_contents($fichier . '.tmp', $json) === false) {
            return false;
        }
        @chmod($fichier . '.tmp', 0600);
        return @rename($fichier . '.tmp', $fichier);
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

/** Vrai si ce code est celui d'un vendeur actif de CE magasin : un code ne vaut que sur le QR code de son magasin. */
function izr_code_vendeur_valide(string $code, string $magasin): bool
{
    $v = izr_conseillers_lire()[$code] ?? null;
    return $v !== null && $v['actif'] && hash_equals($v['magasin'], $magasin);
}

/**
 * Crée le code d'un vendeur, ou retrouve celui qu'il a déjà dans ce magasin (même adresse e-mail) : une formation
 * validée deux fois ne produit pas deux codes. Rend [code, erreur] ; l'un des deux est ''.
 */
function izr_conseiller_creer(string $magasin, string $nom, string $email, string $source = 'console'): array
{
    $annuaire = izr_annuaire();
    $nom = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F<>]/u', '', $nom)));
    $email = strtolower(trim($email));
    if (!isset($annuaire[$magasin]) || $annuaire[$magasin]['type'] !== 'magasin') {
        return ['', 'Ce magasin n\'existe pas.'];
    }
    if ($nom === '' || mb_strlen($nom) > 80 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 160) {
        return ['', 'Indiquez le nom du vendeur et une adresse e-mail valide.'];
    }
    $code = '';
    $ok = izr_conseillers_modifier(function (array &$tous) use ($magasin, $nom, $email, $source, &$code): void {
        foreach ($tous as $c => $v) {
            if (is_array($v) && ($v['magasin'] ?? '') === $magasin && strtolower((string) ($v['email'] ?? '')) === $email) {
                $tous[$c]['actif'] = true; // un vendeur revenu retrouve son code, et l'historique de ses ventes
                $tous[$c]['nom'] = $nom;
                $code = (string) $c;
                return;
            }
        }
        $n = strlen(IZR_CODE_VENDEUR_ALPHABET);
        do {
            $code = '';
            for ($i = 0; $i < IZR_CODE_VENDEUR_LONGUEUR; $i++) {
                $code .= IZR_CODE_VENDEUR_ALPHABET[random_int(0, $n - 1)];
            }
        } while (isset($tous[$code]));
        $tous[$code] = ['magasin' => $magasin, 'nom' => $nom, 'email' => $email, 'cree' => time(), 'actif' => true, 'source' => $source];
    });
    return $ok && $code !== '' ? [$code, ''] : ['', 'Le code vendeur n\'a pas pu être enregistré sur l\'hébergement.'];
}

/** Ferme (ou rouvre) un code vendeur. Les ventes déjà faites restent attribuées. */
function izr_conseiller_activer(string $code, bool $actif): bool
{
    $fait = false;
    return izr_conseillers_modifier(function (array &$tous) use ($code, $actif, &$fait): void {
        if (isset($tous[$code]) && is_array($tous[$code])) {
            $tous[$code]['actif'] = $actif;
            $fait = true;
        }
    }) && $fait;
}

/** Envoie son code au vendeur. Rend false si l'e-mail n'est pas parti. */
function izr_conseiller_envoyer_code(string $code): bool
{
    $v = izr_conseillers_lire()[$code] ?? null;
    if ($v === null || $v['email'] === '') {
        return false;
    }
    $magasin = izr_annuaire()[$v['magasin']]['nom'];
    $lisible = substr($code, 0, 3) . ' ' . substr($code, 3);
    $texte = 'Bonjour ' . $v['nom'] . ",\n\n"
        . "Votre formation IzenRide est validée. Voici votre code vendeur personnel :\n\n"
        . '        ' . $lisible . "\n\n"
        . 'Magasin : ' . $magasin . "\n\n"
        . "Comment l'utiliser\n"
        . "1. Le client scanne le QR code IzenRide de votre magasin.\n"
        . "2. Il choisit son forfait, mensuel ou annuel.\n"
        . "3. Il saisit votre code vendeur avant de payer.\n\n"
        . "Chaque forfait payé avec votre code vous est attribué : vous recevez 5 % des montants encaissés grâce à vous,\n"
        . "remboursements déduits, versés par votre magasin. Sans votre code, la vente revient au magasin seul :\n"
        . "donnez-le à chaque client, il ne peut pas être ajouté après le paiement.\n\n"
        . "Ce code est personnel et ne fonctionne que sur le QR code de votre magasin. Ne le prêtez pas.\n\n"
        . "Une question ? Écrivez-nous à support@izenride.fr.\n\nL'équipe IzenRide\n";
    return izr_courriel($v['email'], 'Votre code vendeur IzenRide : ' . $lisible, $texte);
}
