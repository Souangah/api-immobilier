<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST');
header('Access-Control-Allow-Headers: Content-Type');

$numero = isset($_GET['numero']) ? trim($_GET['numero']) : '';
$matricule = isset($_GET['matricule']) ? trim($_GET['matricule']) : '';

if ($numero === '' && $matricule === '') {
    echo json_encode(['success' => false, 'message' => 'Numéro manquant']);
    exit;
}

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

    // --- 1. Récupérer les contrats ---
    $contrats = [];

    if ($matricule !== '') {
       // CAS MULTI-CONTRATS : seulement les contrats ACTIFS de ce locataire
            $sql = "
                SELECT *
                FROM contrat
                WHERE locataire = :matricule
                  AND etat = 'Actif'
                ORDER BY date_entree DESC
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->bindParam(':matricule', $matricule, PDO::PARAM_STR);
            $stmt->execute();
            $contrats = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Si matricule n'a rien donné, ou si on a que numero : on cherche par numero
    if (empty($contrats) && $numero !== '') {
        $sql = "
            SELECT *
            FROM contrat
            WHERE numero = :numero
               OR local = :numero2
               OR locataire = :numero3
            ORDER BY date_entree DESC
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->bindParam(':numero', $numero, PDO::PARAM_STR);
        $stmt->bindParam(':numero2', $numero, PDO::PARAM_STR);
        $stmt->bindParam(':numero3', $numero, PDO::PARAM_STR);
        $stmt->execute();
        $un = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($un) $contrats = [$un];
    }

    if (empty($contrats)) {
        echo json_encode(['success' => false, 'message' => 'Aucun contrat trouvé']);
        exit;
    }

    // --- 2. Construire un logement par contrat ---
    $baseUrl = 'https://sidneyespace.com/Demo_Immobilier/';
    $logements = [];

    foreach ($contrats as $contrat) {
        // Local
        $local = null;
        $stmtLocal = $pdo->prepare("SELECT * FROM local WHERE code = :code LIMIT 1");
        $stmtLocal->bindParam(':code', $contrat['local'], PDO::PARAM_STR);
        $stmtLocal->execute();
        $local = $stmtLocal->fetch(PDO::FETCH_ASSOC);

        // Mandat
        $mandat = null;
        if ($local && !empty($local['mandat'])) {
            $stmtMandat = $pdo->prepare("SELECT * FROM mandat WHERE numero = :numero LIMIT 1");
            $stmtMandat->bindParam(':numero', $local['mandat'], PDO::PARAM_STR);
            $stmtMandat->execute();
            $mandat = $stmtMandat->fetch(PDO::FETCH_ASSOC);
        }

        // GPS
        $latitude = null;
        $longitude = null;
        if ($mandat && !empty($mandat['numero'])) {
            $stmtGps = $pdo->prepare("SELECT latitude, longitude FROM coordonnee WHERE numero = :numero AND statut != 'Supprimé' ORDER BY coordonee_id DESC LIMIT 1");
            $stmtGps->bindParam(':numero', $mandat['numero'], PDO::PARAM_STR);
            $stmtGps->execute();
            $gps = $stmtGps->fetch(PDO::FETCH_ASSOC);
            if ($gps) {
                $latitude = $gps['latitude'] !== '' ? floatval($gps['latitude']) : null;
                $longitude = $gps['longitude'] !== '' ? floatval($gps['longitude']) : null;
            }
        }

        // Locataire
        $locataire = null;
        $stmtLoc = $pdo->prepare("SELECT matricule, nom_prenom, telephone, solde_compte FROM locataire WHERE matricule = :matricule LIMIT 1");
        $stmtLoc->bindParam(':matricule', $contrat['locataire'], PDO::PARAM_STR);
        $stmtLoc->execute();
        $locataire = $stmtLoc->fetch(PDO::FETCH_ASSOC);

        // PHOTOS - photo_mandat : id, mandat, photo, etat
        $photos = [];
        $image = null;
        if ($mandat && !empty($mandat['numero'])) {
            try {
                $stmtPhoto = $pdo->prepare("SELECT photo FROM photo_mandat WHERE mandat = :mandat AND (etat IS NULL OR etat != 'Supprimé') ORDER BY id ASC");
                $stmtPhoto->bindParam(':mandat', $mandat['numero'], PDO::PARAM_STR);
                $stmtPhoto->execute();
                $rowsPhoto = $stmtPhoto->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rowsPhoto as $row) {
                    $chemin = isset($row['photo']) ? trim($row['photo']) : '';
                    if ($chemin === '') continue;
                    if (strpos($chemin, 'http://') === 0 || strpos($chemin, 'https://') === 0) {
                        $urlPhoto = $chemin;
                    } elseif (strpos($chemin, 'assets/') === 0) {
                        $urlPhoto = $baseUrl . ltrim($chemin, '/');
                    } elseif (strpos($chemin, 'mandat/') === 0) {
                        $urlPhoto = $baseUrl . 'assets/' . ltrim($chemin, '/');
                    } else {
                        $urlPhoto = $baseUrl . 'assets/mandat/' . ltrim($chemin, '/');
                    }
                    $photos[] = $urlPhoto;
                }
            } catch (Exception $ePhoto) {
                $photos = [];
            }
        }
        if (!empty($photos)) $image = $photos[0];

        $logements[] = [
            'numero' => $contrat['numero'],
            'numero_contrat' => $contrat['numero'],
            'matricule' => $contrat['locataire'],
            'etat_contrat' => isset($contrat['etat']) ? $contrat['etat'] : '',
            'date_entree' => $contrat['date_entree'],
            'date_sortie' => $contrat['date_sortie'],
            'duree' => $contrat['duree'],
            'loyer_nu' => $contrat['loyer_nu'],
            'loyer' => $contrat['loyer_nu'],
            'montant_loyer' => $contrat['loyer_nu'],
            'periodicite_loyer' => $contrat['periodicite_loyer'],
            'depot_garantie' => $contrat['depot_garantie'],
            'echeance_bail' => $contrat['echeance_bail'],
            'delai_paiement' => $contrat['delai_paiement'],
            'penalite' => $contrat['penalite'],
            'observations' => !empty($contrat['details']) ? $contrat['details'] : (!empty($local['details']) ? $local['details'] : (!empty($mandat['details']) ? $mandat['details'] : '')),
            'local_code' => $local ? $local['code'] : '',
            'intitule_local' => $local ? $local['intitule'] : '',
            'libelle' => $local ? $local['intitule'] : '',
            'details_local' => $local ? $local['details'] : '',
            'reference_cie' => $local ? $local['reference_cie'] : '',
            'ref_cie' => $local ? $local['reference_cie'] : '',
            'reference_sodeci' => $local ? $local['reference_sodeci'] : '',
            'ref_sodeci' => $local ? $local['reference_sodeci'] : '',
            'nombre_piece' => $local ? $local['nombre_piece'] : '',
            'nb_pieces' => $local ? $local['nombre_piece'] : '',
            'appartement' => $local ? $local['appartement'] : '',
            'internet' => $local ? $local['internet'] : '',
            'statut_local' => $local ? $local['statut'] : '',
            'mandat_numero' => $mandat ? $mandat['numero'] : '',
            'intitule_mandat' => $mandat ? $mandat['intitule'] : '',
            'residence' => $mandat ? $mandat['intitule'] : '',
            'pays' => $mandat ? $mandat['pays'] : '',
            'ville' => $mandat ? $mandat['ville'] : '',
            'quartier' => $mandat ? $mandat['quartier'] : '',
            'adresse' => $mandat ? $mandat['adresse'] : '',
            'details_mandat' => $mandat ? $mandat['details'] : '',
            'type_bien' => $mandat ? $mandat['type_bien'] : '',
            'ilot' => $mandat ? $mandat['ilot'] : '',
            'lot' => $mandat ? $mandat['lot'] : '',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'nom_prenom' => $locataire ? $locataire['nom_prenom'] : '',
            'telephone' => $locataire ? $locataire['telephone'] : '',
            'solde_compte' => $locataire ? $locataire['solde_compte'] : '',
            'image' => $image,
            'photos' => $photos,
        ];
    }

    // Pour compatibilité : logement = 1er contrat, logements = tous
    echo json_encode([
        'success' => true,
        'logement' => $logements[0],
        'logements' => $logements,
        'total' => count($logements)
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}