<?php
/**
 * Point d'arrivée des événements Stripe du compte IZENRIDE (ventes de forfaits en magasin).
 *
 * Stripe appelle cette adresse à chaque souscription, paiement, remboursement ou résiliation. Chaque appel est
 * SIGNÉ : sans la bonne signature, rien n'est lu ni écrit. Le secret de signature n'est jamais dans le dépôt
 * (qui est public) : il est lu dans la variable d'environnement IZR_STRIPE_SIGNATURE ou, à défaut, dans le
 * fichier /espace-pro-stripe.php placé AU-DESSUS du dossier du site :
 *   <?php return ['signature' => 'whsec_…'];
 *
 * Réponses : 200 quand l'événement est enregistré, déjà connu ou sans objet ; 400 si la signature est fausse ;
 * 503 si la base des ventes n'a pas pu être écrite (Stripe renvoie alors l'événement plus tard, rien n'est perdu).
 */

declare(strict_types=1);

define('IZR_PRO', true);
// Transitoire : true tant que l'application n'accorde pas le Premium d'elle-même après un paiement en magasin.
const IZR_PREMIUM_A_LA_MAIN = true;
require __DIR__ . '/espace-pro-lib.php';
require_once __DIR__ . '/espace-pro-ventes.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$repondre = function (int $code, string $texte): void {
    http_response_code($code);
    echo $texte;
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $repondre(404, 'introuvable');
}
$secret = (string) getenv('IZR_STRIPE_SIGNATURE');
if ($secret === '') {
    $fichier = dirname(__DIR__) . '/espace-pro-stripe.php';
    if (is_file($fichier)) {
        $reglage = require $fichier;
        $secret = is_array($reglage) ? (string) ($reglage['signature'] ?? '') : '';
    }
}
if ($secret === '') {
    // Seul un appel qui se présente comme Stripe déclenche l'alerte : un robot de passage ne remplit pas le journal d'erreurs.
    if (preg_match('/^t=\d+,v1=[a-f0-9]{64}/', (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '')) === 1) {
        izr_alerte('stripe-signature', 'Stripe appelle le site mais le secret de signature n\'est pas installé : aucune vente n\'est enregistrée.');
    }
    header('X-Izr-Base: ' . (extension_loaded('pdo_sqlite') ? 'prete' : 'absente'));
    $repondre(503, 'non configuré');
}

$corps = (string) file_get_contents('php://input');
$entete = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
$horodatage = '';
$signatures = [];
foreach (explode(',', $entete) as $morceau) {
    [$cle, $valeur] = array_pad(explode('=', trim($morceau), 2), 2, '');
    if ($cle === 't') {
        $horodatage = $valeur;
    } elseif ($cle === 'v1') {
        $signatures[] = $valeur;
    }
}
$attendue = hash_hmac('sha256', $horodatage . '.' . $corps, $secret);
$valide = false;
foreach ($signatures as $s) {
    $valide = $valide || hash_equals($attendue, $s);
}
if (!$valide || !ctype_digit($horodatage) || abs(time() - (int) $horodatage) > 300 || strlen($corps) > 1048576) {
    $repondre(400, 'signature refusée');
}

$evenement = json_decode($corps, true);
if (!is_array($evenement) || !is_string($evenement['id'] ?? null) || !is_array($evenement['data']['object'] ?? null)) {
    $repondre(400, 'événement illisible');
}
if (empty($evenement['livemode']) && getenv('IZR_STRIPE_MODE_TEST') !== '1') {
    $repondre(200, 'mode test ignoré');
}
$o = $evenement['data']['object'];
$id = $evenement['id'];
$texte = fn ($v): string => is_string($v) ? $v : (is_array($v) && is_string($v['id'] ?? null) ? $v['id'] : '');
$quand = (new DateTimeImmutable('@' . (int) ($evenement['created'] ?? time())))->setTimezone(new DateTimeZone(IZR_FUSEAU_DAFFICHAGE));

try {
    switch ((string) ($evenement['type'] ?? '')) {
        case 'checkout.session.completed':
            $abonnement = $texte($o['subscription'] ?? null);
            if (($o['mode'] ?? '') !== 'subscription' || $abonnement === '') {
                $repondre(200, 'sans abonnement');
            }
            // La référence du paiement vaut « magasin » ou « magasin__CODE » quand le client a saisi un code vendeur (qr.php).
            $morceaux = explode('__', (string) ($o['client_reference_id'] ?? ''), 2);
            $magasin = strtolower($morceaux[0]);
            $vendeur = izr_code_vendeur_propre($morceaux[1] ?? '');
            $a = izr_annuaire()[$magasin] ?? null;
            if ($a === null || $a['type'] !== 'magasin') {
                izr_alerte('vente-sans-magasin', 'Un forfait a été pris sans QR code de magasin reconnu (abonnement ' . $abonnement . ') : aucune commission ne lui est attribuée.');
                $magasin = '';
            }
            // Un code vendeur ne vaut que dans son magasin : contrôlé une seconde fois ici, la référence pouvant être réécrite à la main.
            if ($vendeur !== '' && ($magasin === '' || !izr_code_vendeur_valide($vendeur, $magasin))) {
                $vendeur = '';
            }
            $formule = (string) ($o['metadata']['formule'] ?? '');
            $nouvelle = izr_vente_noter('souscription', $id, $abonnement, $magasin, isset(IZR_FORMULES[$formule]) ? $formule : '', 0, '', $quand, false, $vendeur);
            if ($nouvelle && IZR_PREMIUM_A_LA_MAIN) {
                // Transitoire : tant que l'application n'accorde pas le Premium d'elle-même à l'adresse e-mail du paiement,
                // la direction est prévenue de CHAQUE vente pour l'activer à la main. Aucune donnée du client ne transite ici :
                // son adresse e-mail se lit dans Stripe, à partir du numéro d'abonnement.
                izr_courriel(IZR_ALERTE_A, 'Forfait Premium à activer : ' . ($a['nom'] ?? 'sans magasin') . ' (' . (IZR_FORMULES[$formule] ?? 'formule inconnue') . ')',
                    "Bonjour,\n\nUn client vient de prendre un forfait IZEN RIDE Premium par le QR code d'un magasin.\n\n"
                    . 'Magasin : ' . ($a['nom'] ?? 'non reconnu') . "\n"
                    . 'Formule : ' . (IZR_FORMULES[$formule] ?? 'inconnue') . "\n"
                    . 'Code vendeur : ' . ($vendeur !== '' ? $vendeur : 'aucun') . "\n"
                    . 'Abonnement Stripe : ' . $abonnement . "\n"
                    . 'Quand : ' . $quand->format('d/m/Y à H:i') . " (heure de Paris)\n\n"
                    . "À faire : ouvrez cet abonnement dans Stripe pour lire l'adresse e-mail du client, puis activez son Premium depuis le back-office de l'équipe.\n"
                    . "Ce message est envoyé à chaque vente tant que l'activation automatique n'est pas en place dans l'application.\n");
            }
            break;

        case 'invoice.paid':
            $abonnement = $texte($o['subscription'] ?? ($o['parent']['subscription_details']['subscription'] ?? null));
            $montant = (int) ($o['amount_paid'] ?? 0);
            if ($abonnement === '' || $montant <= 0 || ($o['currency'] ?? '') !== 'eur') {
                $repondre(200, 'facture sans encaissement'); // facture à 0 € du début d'essai, ou hors abonnement
            }
            $ligne = $o['lines']['data'][0] ?? [];
            $prix = $texte($ligne['price'] ?? ($ligne['pricing']['price_details']['price'] ?? null));
            $formule = IZR_STRIPE_PRIX[$prix] ?? '';
            if ($formule === '') {
                $repondre(200, 'autre produit'); // un prix qui n'est pas un forfait de magasin
            }
            $reference = implode('|', array_filter([$texte($o['id'] ?? null), $texte($o['payment_intent'] ?? null), $texte($o['charge'] ?? null)]));
            izr_vente_noter('paiement', $id, $abonnement, '', $formule, $montant, $reference, $quand);
            break;

        case 'charge.refunded':
            $rembourse = (int) ($o['amount_refunded'] ?? 0);
            $reference = implode('|', array_filter([$texte($o['invoice'] ?? null), $texte($o['payment_intent'] ?? null), $texte($o['id'] ?? null)]));
            if ($rembourse <= 0 || $reference === '') {
                $repondre(200, 'sans remboursement');
            }
            // amount_refunded est un CUMUL : seul ce qui dépasse les remboursements déjà notés est enregistré.
            try {
                izr_vente_noter('remboursement', $id, '', '', '', $rembourse, $reference, $quand, true);
            } catch (DomainException $e) {
                // Ce compte ne vend que les forfaits de magasin : un remboursement sans paiement connu est signalé,
                // pour que la commission soit corrigée à la main plutôt qu'oubliée.
                izr_alerte('remboursement-inconnu', 'Stripe signale un remboursement de ' . number_format($rembourse / 100, 2, ',', ' ') . ' € qui ne correspond à aucun paiement enregistré : la commission n\'a pas été retirée.');
                $repondre(200, 'paiement inconnu');
            }
            break;

        case 'charge.dispute.funds_withdrawn':
        case 'charge.dispute.funds_reinstated':
            // Un client conteste le paiement auprès de sa banque : Stripe reprend la somme (puis la rend s'il perd).
            $montant = (int) ($o['amount'] ?? 0);
            $reference = implode('|', array_filter([$texte($o['payment_intent'] ?? null), $texte($o['charge'] ?? null)]));
            try {
                if ($montant <= 0 || $reference === '') {
                    throw new DomainException('litige illisible');
                }
                $nouveau = izr_vente_noter('remboursement', $id, '', '', '', $evenement['type'] === 'charge.dispute.funds_withdrawn' ? $montant : -$montant, $reference, $quand);
            } catch (DomainException $e) {
                izr_alerte('litige-inconnu', 'Stripe signale un litige bancaire de ' . number_format($montant / 100, 2, ',', ' ') . ' € qui ne correspond à aucun paiement enregistré : la commission n\'a pas été corrigée.');
                $repondre(200, 'paiement inconnu');
            }
            if ($nouveau) {
                izr_alerte('litige-bancaire', 'Un client a contesté un paiement de forfait auprès de sa banque (' . number_format($montant / 100, 2, ',', ' ') . ' €). La commission du magasin a été ' . ($evenement['type'] === 'charge.dispute.funds_withdrawn' ? 'retirée' : 'rétablie') . ' automatiquement. Répondez au litige dans Stripe.');
            }
            break;

        case 'customer.subscription.deleted':
            $abonnement = $texte($o['id'] ?? null);
            $prix = $texte($o['items']['data'][0]['price'] ?? null);
            if ($abonnement === '' || !isset(IZR_STRIPE_PRIX[$prix])) {
                $repondre(200, 'autre abonnement');
            }
            izr_vente_noter('resiliation', $id, $abonnement, '', IZR_STRIPE_PRIX[$prix], 0, '', $quand);
            break;

        default:
            $repondre(200, 'ignoré');
    }
} catch (RuntimeException $e) {
    $repondre(503, 'à renvoyer');
}
$repondre(200, 'enregistré');
