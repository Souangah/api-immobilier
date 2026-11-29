<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");

try {
    $conn = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );
} catch (PDOException $e) {
    echo json_encode(["success" => false, "message" => "Connexion DB échouée: " . $e->getMessage()]);
    exit;
}

$matricule = $_GET['matricule'] ?? trim($_POST['matricule'] ?? '');

if (empty($matricule)) {
    echo json_encode(["success" => false, "message" => "Matricule manquant"]);
    exit;
}

try {
    // JOINTURE EXACTE: locataire -> contrat -> local -> mandat
    // locataire.matricule = contrat.locataire
    // contrat.local = local.code
    // local.mandat = mandat.numero
    $sql = "
        SELECT 
            lc.matricule,
            lc.nom_prenom,
            l.code AS code_local,
            l.intitule AS intitule_local,
            l.details AS details_local,
            l.prix_loyer1,
            l.prix_loyer2,
            l.nombre_piece,
            l.statut AS statut_local,
            m.numero AS numero_mandat,
            m.intitule AS intitule_mandat,
            m.ville,
            m.quartier,
            m.adresse AS adresse_mandat,
            m.pays,
            m.type_bien,
            m.type AS type_mandat,
            c.numero AS numero_contrat,
            c.loyer_nu,
            c.date_entree,
            c.date_sortie,
            c.etat AS etat_contrat
        FROM locataire lc
        INNER JOIN contrat c ON c.locataire = lc.matricule
        INNER JOIN local l ON l.code = c.local
        INNER JOIN mandat m ON m.numero = l.mandat
        WHERE lc.matricule = :matricule
        ORDER BY c.date_entree DESC
        LIMIT 1
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute(['matricule' => $matricule]);
    $row = $stmt->fetch();

    if ($row) {
        echo json_encode([
            "success" => true,
            "bien" => [
                "intitule_local" => $row['intitule_local'],
                "code_local" => $row['code_local'],
                "intitule_mandat" => $row['intitule_mandat'],
                "numero_mandat" => $row['numero_mandat'],
                "ville" => $row['ville'],
                "quartier" => $row['quartier'],
                "adresse" => $row['adresse_mandat'],
                "adresse_complete" => $row['adresse_mandat'] . ' - ' . $row['quartier'] . ' - ' . $row['ville'],
                "pays" => $row['pays'],
                "type_bien" => $row['type_bien'],
                "type_mandat" => $row['type_mandat'],
                "loyer" => $row['loyer_nu'] ?: $row['prix_loyer1'],
                "prix_loyer1" => $row['prix_loyer1'],
                "pieces" => $row['nombre_piece'],
                "numero_contrat" => $row['numero_contrat'],
                "locataire" => $row['nom_prenom']
            ],
            "debug" => [
                "matricule" => $matricule,
                "jointure" => "locataire.matricule=contrat.locataire / contrat.local=local.code / local.mandat=mandat.numero"
            ]
        ], JSON_UNESCAPED_UNICODE);

    } else {
        // Debug si rien trouvé - pour voir où ça bloque
        $check1 = $conn->prepare("SELECT COUNT(*) as c FROM contrat WHERE locataire = :m");
        $check1->execute(['m' => $matricule]);
        $hasContrat = $check1->fetch()['c'];

        echo json_encode([
            "success" => false,
            "message" => "Aucun local trouvé",
            "debug" => [
                "matricule_testé" => $matricule,
                "contrat_trouvé" => $hasContrat > 0 ? "OUI ($hasContrat)" : "NON - vérifie contrat.locataire"
            ]
        ]);
    }

} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}