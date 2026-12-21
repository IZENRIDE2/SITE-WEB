<?php
/**
 * Le centre de commandement rend ici le billet que l'onglet vient de lui confier (izr_commandement_entree).
 *
 * Ni page ni donnée : 204 si le billet est bon, une seule fois et dans la minute ; 404 sinon.
 */
declare(strict_types=1);

const IZR_PRO = true;
require __DIR__ . '/espace-pro-lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$billet = $_POST['billet'] ?? null;
http_response_code(is_string($billet) && izr_billet_prendre($billet) ? 204 : 404);
