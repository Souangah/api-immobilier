<?php
ob_start();
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { ob_end_clean(); exit(0); }

ini_set('display_errors', 0);
error_reporting(0);

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );
} catch (Exception $e) {
    ob_end_clean();
    echo json_encode(["success"=>false,"message"=>"Connexion DB échouée"]);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $matricule = $_GET['matricule'] ?? '';
        $contratFiltre = trim($_GET['contrat'] ?? '');
        if (!$matricule) throw new Exception("matricule manquant");

        // --- 1. Contrats Actif du locataire ---
        $sqlContrats = "SELECT numero, local, mandat, loyer_nu, date_debut, date_fin, etat
                        FROM contrat
                        WHERE locataire = :matricule
                        AND etat = 'Actif'
                        ORDER BY date_debut ASC";
        $stmtC = $pdo->prepare($sqlContrats);
        $stmtC->bindParam(':matricule', $matricule, PDO::PARAM_STR);
        $stmtC->execute();
        $contrats = $stmtC->fetchAll();
        $numerosActifs = array_map(fn($c) => (string)$c['numero'], $contrats);

        if ($contratFiltre !== '' && $contratFiltre !== 'TOUS' && !in_array((string)$contratFiltre, $numerosActifs, true)) {
            throw new Exception("Ce contrat ne vous appartient pas");
        }

        // --- 2. Loyers ---
        // Jointure double : par l.contrat OU par l.local -> contrat.local
        // Ça marche même si l.contrat est vide, et même si l.local est vide
        $sqlLoyer = "SELECT
                        l.numero,
                        l.locataire,
                        l.montant,
                        l.reste,
                        l.code_mois,
                        l.mois,
                        l.annee,
                        l.date_echeance,
                        l.etat,
                        l.contrat AS contrat_loyer,
                        l.local AS local_loyer,
                        c.numero AS numero_contrat,
                        c.local AS code_local,
                        c.mandat AS code_mandat,
                        loc.intitule AS intitule_local,
                        loc.quartier AS quartier_local,
                        loc.ville AS ville_local,
                        m.intitule AS intitule_mandat
                     FROM loyer l
                     LEFT JOIN contrat c
                        ON c.locataire = l.locataire
                        AND c.etat = 'Actif'
                        AND (c.numero = l.contrat OR c.local = l.local)
                     LEFT JOIN local loc
                        ON loc.code = COALESCE(c.local, l.local)
                     LEFT JOIN mandat m
                        ON m.numero = COALESCE(c.mandat, loc.mandat)
                     WHERE l.locataire = :matricule
                     AND LOWER(l.etat) IN ('en retard','partiel','en attente','reporter')
                     ORDER BY c.numero ASC, l.date_echeance ASC";
        $stmt = $pdo->prepare($sqlLoyer);
        $stmt->bindParam(':matricule', $matricule, PDO::PARAM_STR);
        $stmt->execute();
        $loyersBruts = $stmt->fetchAll();

        $loyers = [];
        // Clé unique = numero + contrat, pas numero seul
        $loyerParCle = [];
        foreach ($loyersBruts as $l) {
            $contratLoyer = (string)($l['contrat_loyer'] ?: $l['numero_contrat'] ?: '');
            // Si toujours vide et 1 seul contrat Actif, on rattache à celui-là
            if ($contratLoyer === '' && count($contrats) === 1) {
                $contratLoyer = (string)$contrats[0]['numero'];
                $l['code_local'] = $contrats[0]['local'];
            }
            // On ne garde que les loyers des contrats Actif
            if ($contratLoyer !== '' && !in_array($contratLoyer, $numerosActifs, true)) continue;
            // Filtre demandé
            if ($contratFiltre !== '' && $contratFiltre !== 'TOUS' && $contratLoyer !== (string)$contratFiltre) continue;

            $l['contrat'] = $contratLoyer;
            $l['local'] = $l['code_local'] ?: $l['local_loyer'] ?: '';
            unset($l['contrat_loyer'], $l['numero_contrat'], $l['local_loyer']);
            $loyers[] = $l;
            $loyerParCle[$l['numero'] . '|' . $contratLoyer] = $l;
            // Secours : aussi par numero seul si unique
            if (!isset($loyerParCle[$l['numero']])) $loyerParCle[$l['numero']] = $l;
        }

        // --- 3. Reports ---
        $sqlReport = "SELECT * FROM report_loyer WHERE locataire = :matricule ORDER BY date DESC";
        $stmt2 = $pdo->prepare($sqlReport);
        $stmt2->bindParam(':matricule', $matricule, PDO::PARAM_STR);
        $stmt2->execute();
        $reportsBruts = $stmt2->fetchAll();

        $reports = [];
        foreach ($reportsBruts as $r) {
            $contratReport = '';
            $intituleLocalReport = '';
            // Le report n'a pas de colonne contrat, on le retrouve via son loyer
            // On essaie d'abord numero + contrat si l'app l'a envoyé un jour, sinon numero seul
            $cle = (string)$r['loyer'] . '|' . (string)($r['contrat'] ?? '');
            if (isset($loyerParCle[$cle])) {
                $contratReport = (string)$loyerParCle[$cle]['contrat'];
                $intituleLocalReport = $loyerParCle[$cle]['intitule_local'] ?? '';
            } elseif (isset($loyerParCle[(string)$r['loyer']])) {
                $contratReport = (string)$loyerParCle[(string)$r['loyer']]['contrat'];
                $intituleLocalReport = $loyerParCle[(string)$r['loyer']]['intitule_local'] ?? '';
            } else {
                // Loyer déjà payé / plus dans la liste : on le recherche directement
                $q = $pdo->prepare("SELECT contrat, local FROM loyer WHERE numero = :num AND locataire = :mat LIMIT 1");
                $q->bindParam(':num', $r['loyer'], PDO::PARAM_STR);
                $q->bindParam(':mat', $matricule, PDO::PARAM_STR);
                $q->execute();
                $found = $q->fetch();
                if ($found) {
                    $contratReport = (string)($found['contrat'] ?? '');
                    if ($contratReport === '' && !empty($found['local'])) {
                        $q2 = $pdo->prepare("SELECT numero FROM contrat WHERE locataire = :mat AND local = :local AND etat = 'Actif' LIMIT 1");
                        $q2->bindParam(':mat', $matricule, PDO::PARAM_STR);
                        $q2->bindParam(':local', $found['local'], PDO::PARAM_STR);
                        $q2->execute();
                        $c2 = $q2->fetch();
                        if ($c2) $contratReport = (string)$c2['numero'];
                    }
                }
            }
            if ($contratFiltre !== '' && $contratFiltre !== 'TOUS' && $contratReport !== (string)$contratFiltre) continue;
            $r['contrat'] = $contratReport;
            $r['intitule_local'] = $intituleLocalReport;
            $reports[] = $r;
        }

        // --- 4. Logements = contrats Actif enrichis via local ---
        $logements = [];
        foreach ($contrats as $c) {
            $q = $pdo->prepare("SELECT intitule, quartier, ville FROM local WHERE code = :code LIMIT 1");
            $q->bindParam(':code', $c['local'], PDO::PARAM_STR);
            $q->execute();
            $loc = $q->fetch();
            $logements[] = [
                'numero' => $c['numero'],
                'numero_contrat' => $c['numero'],
                'local' => $c['local'],
                'local_code' => $c['local'],
                'mandat' => $c['mandat'],
                'intitule_local' => $loc['intitule'] ?? $c['local'],
                'quartier' => $loc['quartier'] ?? '',
                'ville' => $loc['ville'] ?? '',
            ];
        }

        ob_end_clean();
        echo json_encode(["success"=>true, "loyers"=>$loyers, "reports"=>$reports, "logements"=>$logements, "contrats"=>$logements]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents("php://input"), true);
        $matricule = trim($input['matricule'] ?? '');
        $loyer_numero = trim($input['loyer'] ?? $input['id_loyer'] ?? '');
        $contratPost = trim($input['contrat'] ?? '');
        $motif = trim($input['motif_report'] ?? $input['motif'] ?? '');
        $date_report = $input['date_report'] ?? date('Y-m-d', strtotime('+15 days'));

        if (!$matricule || !$loyer_numero || !$motif) throw new Exception("Champs manquants");
        if (mb_strlen($motif) < 10) throw new Exception("Motif trop court (10 caractères min)");
        if ($date_report < date('Y-m-d')) throw new Exception("La date de report ne peut pas être dans le passé");

        // Loyer appartient au locataire ?
        $qL = $pdo->prepare("SELECT numero, contrat, local, locataire FROM loyer WHERE numero = :num AND locataire = :mat LIMIT 1");
        $qL->bindParam(':num', $loyer_numero, PDO::PARAM_STR);
        $qL->bindParam(':mat', $matricule, PDO::PARAM_STR);
        $qL->execute();
        $loyerFound = $qL->fetch();
        if (!$loyerFound) throw new Exception("Ce loyer ne vous appartient pas");

        // Contrat réel du loyer : par contrat, sinon par local
        $contratReel = (string)($loyerFound['contrat'] ?? '');
        if ($contratReel === '' && !empty($loyerFound['local'])) {
            $qC2 = $pdo->prepare("SELECT numero FROM contrat WHERE locataire = :mat AND local = :local AND etat = 'Actif' LIMIT 1");
            $qC2->bindParam(':mat', $matricule, PDO::PARAM_STR);
            $qC2->bindParam(':local', $loyerFound['local'], PDO::PARAM_STR);
            $qC2->execute();
            $cTmp = $qC2->fetch();
            if ($cTmp) $contratReel = (string)$cTmp['numero'];
        }

        if ($contratPost !== '' && $contratReel !== '' && $contratReel !== (string)$contratPost) {
            throw new Exception("Ce loyer n'appartient pas à ce contrat");
        }
        // Si l'app n'a pas envoyé de contrat, on utilise le réel
        if ($contratPost === '') $contratPost = $contratReel;

        // Contrat Actif ?
        if ($contratPost !== '') {
            $qC = $pdo->prepare("SELECT numero FROM contrat WHERE locataire = :mat AND numero = :contrat AND etat = 'Actif' LIMIT 1");
            $qC->bindParam(':mat', $matricule, PDO::PARAM_STR);
            $qC->bindParam(':contrat', $contratPost, PDO::PARAM_STR);
            $qC->execute();
            if (!$qC->fetch()) throw new Exception("Ce contrat n'est pas actif");
        }

        $sqlCheck = "SELECT report_id FROM report_loyer WHERE locataire = :locataire AND loyer = :loyer AND etat_report = 'En attente' LIMIT 1";
        $check = $pdo->prepare($sqlCheck);
        $check->bindParam(':locataire', $matricule, PDO::PARAM_STR);
        $check->bindParam(':loyer', $loyer_numero, PDO::PARAM_STR);
        $check->execute();
        if ($check->fetch()) throw new Exception("Vous avez déjà une demande en attente pour ce loyer");

        // ID unique même si 2 demandes dans la même seconde
        $report_id = 'REP' . date("YmdHis") . rand(10, 99);
        $preuve = '';
        $etat_report = 'En attente';
        $date_crea = date('Y-m-d');

        $sqlInsert = "INSERT INTO report_loyer
                (report_id, locataire, loyer, date_report, motif_report, preuve_repport, etat_report, date, reporter_par)
                VALUES
                (:report_id, :locataire, :loyer, :date_report, :motif_report, :preuve, :etat_report, :date_crea, :reporter_par)";

        $stmt = $pdo->prepare($sqlInsert);
        $stmt->bindParam(':report_id', $report_id, PDO::PARAM_STR);
        $stmt->bindParam(':locataire', $matricule, PDO::PARAM_STR);
        $stmt->bindParam(':loyer', $loyer_numero, PDO::PARAM_STR);
        $stmt->bindParam(':date_report', $date_report, PDO::PARAM_STR);
        $stmt->bindParam(':motif_report', $motif, PDO::PARAM_STR);
        $stmt->bindParam(':preuve', $preuve, PDO::PARAM_STR);
        $stmt->bindParam(':etat_report', $etat_report, PDO::PARAM_STR);
        $stmt->bindParam(':date_crea', $date_crea, PDO::PARAM_STR);
        $stmt->bindParam(':reporter_par', $matricule, PDO::PARAM_STR);
        $stmt->execute();

        ob_end_clean();
        echo json_encode(["success"=>true, "message"=>"Demande enregistrée", "report_id"=>$report_id]);
        exit;
    }

} catch (Exception $e) {
    ob_end_clean();
    echo json_encode(["success"=>false,"message"=>$e->getMessage()]);
    exit;
}