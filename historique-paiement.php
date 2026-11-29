<?php
// ============================================================
// historique-paiement.php  (sidneyespace.net/paiement/)
//
// GET ?matricule=XXX
//   -> tous les paiements du locataire, chacun avec son contrat
//      et son logement (un locataire peut avoir plusieurs contrats)
//   -> "logements" : la liste des contrats qui ont des paiements
// ============================================================
ob_start();
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");

ini_set('display_errors', 0);
error_reporting(0);

function reponse($data) {
    ob_end_clean();
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$matricule = trim($_GET['matricule'] ?? '');
if ($matricule === '') {
    reponse(["success" => false, "message" => "matricule requis"]);
}

try {
   
   include "database/db.php";

    // Paiements du locataire + contrat et logement du loyer payé.
    // Contrat : celui du loyer ; s'il est vide, celui du locataire sur le même local.
    $stmt = $pdo->prepare("
        SELECT
            p.*,
            l.mois,
            l.annee,
            l.local AS local_code,
            COALESCE(
                NULLIF(TRIM(l.contrat), ''),
                (
                    SELECT c2.numero
                    FROM contrat c2
                    WHERE c2.locataire = l.locataire
                      AND c2.local = l.local
                    ORDER BY c2.date_entree DESC
                    LIMIT 1
                ),
                ''
            ) AS contrat,
            lc.intitule AS intitule_local
        FROM paiement p
        LEFT JOIN loyer l  ON l.numero = p.id_loyer
        LEFT JOIN local lc ON lc.code  = l.local
        WHERE (p.nom_prenom = :mat OR l.locataire = :mat2)
        ORDER BY p.date_paiement DESC, p.id_paiement DESC
    ");
    $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
    $stmt->bindParam(':mat2', $matricule, PDO::PARAM_STR);
    $stmt->execute();
    $paiements = $stmt->fetchAll();

    // Liste des logements (un par contrat) pour le filtre de l'application
    $logements = [];
    $vus = [];
    foreach ($paiements as $p) {
        $cle = (string)($p['contrat'] ?? '');
        if (isset($vus[$cle])) continue;
        $vus[$cle] = true;
        $logements[] = [
            'contrat'        => $cle,
            'local_code'     => (string)($p['local_code'] ?? ''),
            'intitule_local' => (string)($p['intitule_local'] ?? ''),
        ];
    }
    usort($logements, function ($a, $b) {
        return strcmp($a['contrat'], $b['contrat']);
    });

    reponse([
        "success"   => true,
        "paiements" => $paiements,
        "logements" => $logements
    ]);

} catch (Exception $e) {
    reponse(["success" => false, "message" => "Erreur serveur", "error" => $e->getMessage()]);
}