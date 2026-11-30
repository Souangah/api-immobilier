<?php
ob_start();
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    ob_end_clean();
    exit;
}

ini_set('display_errors', 0);
error_reporting(0);
date_default_timezone_set('Africa/Abidjan');

function reponse($data) {
    ob_end_clean();
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = new PDO(
        'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
        'u339515146_demoimmobilier',
        'Demo_Immobilier01@!',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    $moisCourant  = (int)date('n');
    $anneeCourante = (int)date('Y');

    // ================= GET =================
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $matricule     = trim($_GET['matricule'] ?? '');
        $contratFiltre = trim($_GET['contrat'] ?? '');

        if ($matricule === '') {
            reponse(["success" => false, "message" => "matricule requis"]);
        }

        // 1. Locataire
        $stmt = $pdo->prepare("SELECT matricule FROM locataire WHERE matricule = :mat LIMIT 1");
        $stmt->execute([':mat' => $matricule]);
        $locataire = $stmt->fetch();
        if (!$locataire) {
            reponse(["success" => false, "message" => "Locataire introuvable"]);
        }
        $mat = $locataire['matricule'];

        // 2. Tous les contrats ACTIFS du locataire (logements)
        $stmt = $pdo->prepare("
            SELECT
                c.numero AS numero,
                c.numero AS numero_contrat,
                c.locataire,
                c.local  AS local_code,
                c.local  AS local,
                lc.intitule AS intitule_local
            FROM contrat c
            LEFT JOIN local lc ON lc.code = c.local
            WHERE c.locataire = :mat
              AND LOWER(TRIM(c.etat)) = 'actif'
            ORDER BY c.numero ASC
        ");
        $stmt->execute([':mat' => $mat]);
        $contratsActifs = $stmt->fetchAll();
        $numerosContrats = array_column($contratsActifs, 'numero');

        if (empty($numerosContrats)) {
            reponse([
                "success" => true,
                "mois_serveur" => $moisCourant,
                "annee_serveur" => $anneeCourante,
                "logements" => [],
                "loyers" => [],
                "loyers_reportes" => [],
                "reports" => []
            ]);
        }

        // Filtre sur un seul contrat (doit appartenir au locataire et être actif)
        $filtreSql = '';
        $filtreParam = [];
        if ($contratFiltre !== '' && $contratFiltre !== 'TOUS') {
            if (!in_array($contratFiltre, $numerosContrats, true)) {
                reponse(["success" => false, "message" => "Contrat introuvable ou non actif"]);
            }
            $filtreSql = " AND c.numero = :contrat_filtre ";
            $filtreParam = [':contrat_filtre' => $contratFiltre];
        }

        // Mois / année du loyer : code_mois et annee, sinon date_echeance en secours
        $moisExpr  = "(CASE WHEN TRIM(l.code_mois) REGEXP '^[0-9]+$' THEN CAST(TRIM(l.code_mois) AS UNSIGNED) ELSE MONTH(l.date_echeance) END)";
        $anneeExpr = "(CASE WHEN TRIM(l.annee) REGEXP '^[0-9]+$' THEN CAST(TRIM(l.annee) AS UNSIGNED) ELSE YEAR(l.date_echeance) END)";

        // Rattachement loyer -> contrat actif : par l.contrat, ou par le local si l.contrat est vide
        $joinContrat = "
            INNER JOIN contrat c
                ON c.locataire = l.locataire
               AND LOWER(TRIM(c.etat)) = 'actif'
               AND (
                    l.contrat = c.numero
                    OR ((l.contrat IS NULL OR TRIM(l.contrat) = '') AND l.local = c.local)
               )
            LEFT JOIN local lc ON lc.code = c.local
        ";

        $colonnes = "
            l.numero AS numero,
            l.montant, l.avance, l.reste,
            l.mois, l.annee, l.code_mois,
            l.date_echeance, l.type,
            l.etat AS etat,
            c.numero AS contrat,
            c.numero AS numero_contrat,
            lc.intitule AS intitule_local,
            lc.code AS local_code
        ";

        // 3. Loyers à reporter : En retard (tous mois) + En attente (mois en cours)
        $sql = "
            SELECT $colonnes
            FROM loyer l
            $joinContrat
            WHERE l.locataire = :mat
              $filtreSql
              AND (
                    LOWER(l.etat) LIKE '%retard%'
                    OR (
                        LOWER(TRIM(l.etat)) = 'en attente'
                        AND $moisExpr = :mois
                        AND $anneeExpr = :annee
                    )
              )
            ORDER BY c.numero ASC, l.date_echeance ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge(
            [':mat' => $mat, ':mois' => $moisCourant, ':annee' => $anneeCourante],
            $filtreParam
        ));
        $loyers = $stmt->fetchAll();

        // 4. Loyers déjà reportés (état Reporter) pour l'onglet "Reportés"
        $sql = "
            SELECT $colonnes
            FROM loyer l
            $joinContrat
            WHERE l.locataire = :mat
              $filtreSql
              AND LOWER(TRIM(l.etat)) IN ('reporter', 'reporté')
            ORDER BY c.numero ASC, l.date_echeance ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([':mat' => $mat], $filtreParam));
        $loyersReportes = $stmt->fetchAll();

        // 5. Demandes de report du locataire (la table n'a pas de colonne contrat :
        //    on la retrouve via le loyer, puis via le local)
        $stmt = $pdo->prepare("
            SELECT
                r.report_id,
                r.loyer,
                r.date_report,
                r.motif_report,
                r.etat_report,
                c.numero AS contrat,
                lc.intitule AS intitule_local
            FROM report_loyer r
            LEFT JOIN loyer l ON l.numero = r.loyer
            LEFT JOIN contrat c
                   ON c.locataire = r.locataire
                  AND (
                        l.contrat = c.numero
                        OR ((l.contrat IS NULL OR TRIM(l.contrat) = '') AND l.local = c.local)
                  )
            LEFT JOIN local lc ON lc.code = c.local
            WHERE r.locataire = :mat
            ORDER BY r.report_id DESC
        ");
        $stmt->execute([':mat' => $mat]);
        $reportsBruts = $stmt->fetchAll();

        // Dédoublonnage (un report ne doit apparaître qu'une fois) + filtre contrat
        $reports = [];
        $vus = [];
        foreach ($reportsBruts as $r) {
            if (isset($vus[$r['report_id']])) continue;
            if ($filtreSql !== '' && (string)$r['contrat'] !== $contratFiltre) continue;
            $vus[$r['report_id']] = true;
            $reports[] = $r;
        }

        reponse([
            "success" => true,
            "mois_serveur" => $moisCourant,
            "annee_serveur" => $anneeCourante,
            "logements" => $contratsActifs,
            "loyers" => $loyers,
            "loyers_reportes" => $loyersReportes,
            "reports" => $reports
        ]);
    }

    // ================= POST : envoyer un report =================
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input      = json_decode(file_get_contents("php://input"), true) ?? [];
        $matricule  = trim($input['matricule'] ?? '');
        $loyerNum   = trim($input['loyer'] ?? '');
        $contratPost = trim($input['contrat'] ?? '');
        $motif      = trim($input['motif_report'] ?? '');
        $dateReport = trim($input['date_report'] ?? '');

        if ($matricule === '' || $loyerNum === '') {
            reponse(["success" => false, "message" => "matricule et loyer requis"]);
        }
        if (mb_strlen($motif, 'UTF-8') < 10) {
            reponse(["success" => false, "message" => "Motif minimum 10 caractères"]);
        }
        if ($dateReport === '' || $dateReport < date('Y-m-d')) {
            reponse(["success" => false, "message" => "Date de report invalide (ne peut pas être dans le passé)"]);
        }

        // 1. Le loyer appartient au locataire ?
        $stmt = $pdo->prepare("
            SELECT numero, contrat, local, etat, code_mois, annee, date_echeance
            FROM loyer
            WHERE numero = :num AND locataire = :mat
            LIMIT 1
        ");
        $stmt->execute([':num' => $loyerNum, ':mat' => $matricule]);
        $loyer = $stmt->fetch();
        if (!$loyer) {
            reponse(["success" => false, "message" => "Ce loyer ne vous appartient pas"]);
        }

        // 2. Contrat réel du loyer : par contrat, sinon par local (contrats actifs)
        $contratReel = trim((string)$loyer['contrat']);
        if ($contratReel === '' && !empty($loyer['local'])) {
            $stmt = $pdo->prepare("
                SELECT numero FROM contrat
                WHERE locataire = :mat AND local = :local AND LOWER(TRIM(etat)) = 'actif'
                LIMIT 1
            ");
            $stmt->execute([':mat' => $matricule, ':local' => $loyer['local']]);
            $c = $stmt->fetch();
            if ($c) $contratReel = (string)$c['numero'];
        }
        if ($contratPost !== '' && $contratReel !== '' && $contratPost !== $contratReel) {
            reponse(["success" => false, "message" => "Ce loyer n'appartient pas à ce contrat"]);
        }
        if ($contratReel === '') $contratReel = $contratPost;

        // 3. Le contrat doit être actif
        $stmt = $pdo->prepare("
            SELECT numero FROM contrat
            WHERE numero = :contrat AND locataire = :mat AND LOWER(TRIM(etat)) = 'actif'
            LIMIT 1
        ");
        $stmt->execute([':contrat' => $contratReel, ':mat' => $matricule]);
        if (!$stmt->fetch()) {
            reponse(["success" => false, "message" => "Contrat introuvable ou non actif"]);
        }

        // 4. Le loyer doit être reportable
        $etat = mb_strtolower(trim($loyer['etat']), 'UTF-8');
        $mois  = preg_match('/^\d+$/', trim($loyer['code_mois'])) ? (int)$loyer['code_mois'] : (int)date('n', strtotime($loyer['date_echeance']));
        $annee = preg_match('/^\d+$/', trim($loyer['annee'])) ? (int)$loyer['annee'] : (int)date('Y', strtotime($loyer['date_echeance']));
        $estRetard = strpos($etat, 'retard') !== false;
        $estAttenteMoisCourant = ($etat === 'en attente' && $mois === $moisCourant && $annee === $anneeCourante);
        if (!$estRetard && !$estAttenteMoisCourant) {
            reponse(["success" => false, "message" => "Ce loyer ne peut pas être reporté (il doit être En retard ou En attente du mois en cours)"]);
        }

        // 5. Pas de doublon
        $stmt = $pdo->prepare("
            SELECT report_id FROM report_loyer
            WHERE locataire = :mat AND loyer = :loyer AND etat_report = 'En attente'
            LIMIT 1
        ");
        $stmt->execute([':mat' => $matricule, ':loyer' => $loyerNum]);
        if ($stmt->fetch()) {
            reponse(["success" => false, "message" => "Une demande est déjà en attente pour ce loyer"]);
        }

        // 6. Insertion (colonnes réelles de report_loyer)
        $reportId = 'REP' . date('YmdHis') . rand(10, 99);
        $stmt = $pdo->prepare("
            INSERT INTO report_loyer
                (report_id, locataire, loyer, date_report, motif_report, preuve_repport, etat_report, `date`, reporter_par)
            VALUES
                (:report_id, :locataire, :loyer, :date_report, :motif, 'Locataire', 'En attente', :date_crea, :reporter_par)
        ");
        $stmt->execute([
            ':report_id'    => $reportId,
            ':locataire'    => $matricule,
            ':loyer'        => $loyerNum,
            ':date_report'  => $dateReport,
            ':motif'        => $motif,
            ':date_crea'    => date('Y-m-d'),
            ':reporter_par' => $matricule
        ]);

        reponse(["success" => true, "message" => "Demande envoyée, état : En attente", "report_id" => $reportId]);
    }

    reponse(["success" => false, "message" => "Méthode non autorisée"]);

} catch (Exception $e) {
    reponse(["success" => false, "message" => "Erreur serveur", "error" => $e->getMessage()]);
}