<?php
ob_start();

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    ob_end_clean();
    exit(0);
}

ini_set('display_errors', 0);
error_reporting(0);

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );
} catch (Exception $e) {
    ob_end_clean();
    echo json_encode(["success" => false]);
    exit;
}

$matricule = $_GET['matricule'] ?? '';
$contratFiltre = trim($_GET['contrat'] ?? '');

if (!$matricule) {
    ob_end_clean();
    echo json_encode([
        "success" => false,
        "message" => "matricule manquant"
    ]);
    exit;
}

// --- Si un contrat est demandé, on vérifie qu'il appartient au locataire ---
if ($contratFiltre !== '' && $contratFiltre !== 'TOUS') {
    $check = $pdo->prepare("SELECT numero FROM contrat WHERE locataire = :mat AND numero = :contrat LIMIT 1");
    $check->bindParam(':mat', $matricule, PDO::PARAM_STR);
    $check->bindParam(':contrat', $contratFiltre, PDO::PARAM_STR);
    $check->execute();
    if (!$check->fetch()) {
        ob_end_clean();
        echo json_encode(["success" => false, "message" => "Ce contrat ne vous appartient pas"]);
        exit;
    }
}

$sql = "
    SELECT
        r.reclamation_id,
        r.ordre,
        r.mandat,
        r.contrat,
        r.local,
        r.titre,
        r.objet,
        r.date_reclamation,
        r.heure_reclamation,
        r.etat,
        r.agent_traiteur,
        r.niveau_reclamation,
        r.observation,
        r.cible_charge,
        r.date_debut_traitement,
        r.date_fin_traitement,
        r.nom_prenon_agent,
        r.telephone_agent,
        r.date_validation,
        r.heure_validation,
        r.valider_par,
        r.facture,
        r.preuve_reclamation,
        r.preuve_cloture,
        r.commentaire_cloture,

        l.intitule AS intitule_local,

        m.intitule AS intitule_mandat,
        m.ville AS ville_mandat,
        m.quartier AS quartier_mandat,

        u.nom_prenom AS agent_nom_prenom,
        u.telephone AS agent_telephone,
        u.fonction AS agent_fonction,
        u.role AS agent_role

    FROM nouvelle_reclamation r

    LEFT JOIN local l
        ON l.code = r.local

    LEFT JOIN mandat m
        ON m.numero = r.mandat

    LEFT JOIN utilisateur u
        ON u.matricule = r.agent_traiteur

    WHERE
        r.locataire = :m
        AND r.etat = 'En cours'
";

if ($contratFiltre !== '' && $contratFiltre !== 'TOUS') {
    $sql .= " AND r.contrat = :contrat ";
}

$sql .= "
    ORDER BY
        r.date_reclamation DESC,
        r.heure_reclamation DESC
";

$stmt = $pdo->prepare($sql);
$stmt->bindParam(':m', $matricule, PDO::PARAM_STR);
if ($contratFiltre !== '' && $contratFiltre !== 'TOUS') {
    $stmt->bindParam(':contrat', $contratFiltre, PDO::PARAM_STR);
}
$stmt->execute();

$reclamations = $stmt->fetchAll();

ob_end_clean();

echo json_encode([
    "success" => true,
    "reclamations" => $reclamations
]);