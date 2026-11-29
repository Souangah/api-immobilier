<?php
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    $input = json_decode(file_get_contents("php://input"), true);
    $matricule = $_GET['matricule'] ?? $input['matricule'] ?? '';
    $telephone = $_GET['telephone'] ?? $input['telephone'] ?? '';

    if (empty($matricule) && empty($telephone)) {
        echo json_encode(["success" => false, "message" => "matricule ou telephone requis"]);
        exit;
    }

    // 1. Récupérer le locataire
    if (!empty($matricule)) {
        $stmt = $pdo->prepare("SELECT * FROM locataire WHERE matricule = :id LIMIT 1");
        $stmt->execute([':id' => $matricule]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM locataire WHERE telephone = :tel LIMIT 1");
        $stmt->execute([':tel' => $telephone]);
    }
    $locataire = $stmt->fetch();

    if (!$locataire) {
        echo json_encode(["success" => false, "message" => "Locataire introuvable"]);
        exit;
    }

    $mat = $locataire['matricule'];

    // 2. Récupérer tous les loyers avec jointures
    $sql = "
        SELECT
            l.numero as loyer_numero,
            l.montant,
            l.avance,
            l.reste,
            l.mois,
            l.annee,
            l.code_mois,
            l.date_echeance,
            l.type,
            l.etat as loyer_etat,
            l.contrat as contrat_numero,
            lc.intitule as local_intitule,
            lc.code as local_code,
            lc.prix_loyer1,
            lc.details as local_details,
            m.adresse as mandat_adresse,
            m.quartier,
            m.ville,
            m.intitule as mandat_intitule,
            m.numero as mandat_numero,
            c.loyer_nu,
            c.numero as num_contrat,
            c.date_entree,
            c.date_sortie
        FROM loyer l
        LEFT JOIN local lc ON l.local = lc.code
        LEFT JOIN mandat m ON lc.mandat = m.numero
        LEFT JOIN contrat c ON l.contrat = c.numero
        WHERE l.locataire = :mat
        ORDER BY l.annee DESC, CAST(l.code_mois AS UNSIGNED) DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':mat' => $mat]);
    $loyers = $stmt->fetchAll();

    // 3. Stats pour tes 4 états réels
    $payes = 0; $retard = 0; $partiel = 0; $attente = 0; $montantDu = 0;
    foreach ($loyers as $l) {
        $etat = strtolower($l['loyer_etat']);
        if (strpos($etat, 'payer') !== false || strpos($etat, 'payé') !== false || strpos($etat, 'paye') !== false) {
            $payes++;
        } elseif (strpos($etat, 'retard') !== false) {
            $retard++;
            $montantDu += (int)str_replace([' ', ','], '', $l['reste'] ?: $l['montant']);
        } elseif (strpos($etat, 'partiel') !== false) {
            $partiel++;
            $montantDu += (int)str_replace([' ', ','], '', $l['reste'] ?: $l['montant']);
        } else {
            $attente++;
            $montantDu += (int)str_replace([' ', ','], '', $l['reste'] ?: $l['montant']);
        }
    }

    // 4. Trouver le loyer du mois en cours (Août 2026)
    $moisActuel = date('n'); // 8
    $anneeActuelle = date('Y'); // 2026
    $loyerActuel = null;

    foreach ($loyers as $l) {
        if ((int)$l['code_mois'] === (int)$moisActuel && (int)$l['annee'] === (int)$anneeActuelle) {
            $loyerActuel = $l;
            break;
        }
    }

    // Si pas de loyer pour ce mois, on prend le prochain non payé (le plus proche)
    if (!$loyerActuel) {
        $nonPayes = array_filter($loyers, function($l) {
            $e = strtolower($l['loyer_etat']);
            return strpos($e, 'payer') === false && strpos($e, 'payé') === false;
        });
        // tri par date d'échéance la plus proche
        usort($nonPayes, function($a,$b) {
            return strtotime($a['date_echeance']) - strtotime($b['date_echeance']);
        });
        $loyerActuel = !empty($nonPayes) ? reset($nonPayes) : ($loyers[0] ?? null);
    }

    // 5. Bien actuel = le bien du loyer le plus récent (pas le plus vieux)
    $bienSource = $loyers[0] ?? null;

    echo json_encode([
        "success" => true,
        "mois_serveur" => $moisActuel,
        "annee_serveur" => $anneeActuelle,
        "locataire" => [
            "matricule" => $locataire['matricule'],
            "nom_prenom" => $locataire['nom_prenom'],
            "telephone" => $locataire['telephone'],
            "email" => $locataire['email'],
            "statut" => $locataire['statut']
        ],
        "bien_actuel" => $bienSource ? [
            "intitule_local" => $bienSource['local_intitule'],
            "code_local" => $bienSource['local_code'],
            "adresse_mandat" => $bienSource['mandat_adresse'],
            "quartier" => $bienSource['quartier'],
            "ville" => $bienSource['ville'],
            "mandat_intitule" => $bienSource['mandat_intitule'],
            "adresse_complete" => trim($bienSource['mandat_adresse']. ', '. $bienSource['quartier']. ', '. $bienSource['ville'], ', ')
        ] : null,
        "loyer_actuel" => $loyerActuel, // <--- UTILISE CELUI-CI DANS TON APP
        "stats" => [
            "total_loyers" => count($loyers),
            "payes" => $payes,
            "retard" => $retard,
            "partiel" => $partiel,
            "attente" => $attente,
            "impayes" => $retard + $partiel + $attente,
            "montant_du" => $montantDu
        ],
        "loyers" => $loyers
    ], JSON_UNESCAPED_UNICODE);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Erreur serveur", "error" => $e->getMessage()]);
}