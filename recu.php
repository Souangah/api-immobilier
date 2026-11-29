<?php
// ============================================================
// recu.php  (à placer dans sidneyespace.net/paiement/)
//
// Génère le MÊME reçu PDF que la page web (FPDF + QR code),
// mais sans session : l'accès se fait avec le matricule du locataire.
//
//   GET recu.php?loyer=ID_LOYER&matricule=XXX
//   GET recu.php?numero=ID_PAIEMENT&matricule=XXX   (retrouve le loyer du paiement)
//
// Le reçu n'est délivré que si le loyer appartient bien au matricule.
// ============================================================
ob_start();
ini_set('display_errors', 0);
error_reporting(0);
date_default_timezone_set('Africa/Abidjan');

// ------------------------------------------------------------
// CONFIGURATION
// ------------------------------------------------------------

// URL de la page web de détail du reçu (c'est elle que le QR code ouvre).
// ⚠ À vérifier : mettre l'URL publique réelle de detail-recu.php sur ton application web.
const URL_DETAIL_RECU = 'https://s-immobilier.net/detail-recu.php';

// Chemins des ressources de l'application web (laisser null = détection automatique).
// Exemple : const CHEMIN_FPDF = '/home/u339515146/domains/.../libraries/fpdf/fpdf.php';
const CHEMIN_FPDF = null;
const CHEMIN_QR   = null; // .../libraries/phpqrcode/qrlib.php
const CHEMIN_LOGO = null; // .../assets/logo.png

// ------------------------------------------------------------
// OUTILS
// ------------------------------------------------------------

function erreurTexte($code, $message) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

// Cherche un fichier de l'application web (libraries/..., assets/...) autour de ce dossier
function trouverFichier($relatif, $manuel = null) {
    if ($manuel && is_file($manuel)) {
        return $manuel;
    }
    $bases = [__DIR__, dirname(__DIR__), dirname(__DIR__, 2), dirname(__DIR__, 3)];
    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $bases[] = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\');
    }
    foreach ($bases as $base) {
        $chemin = $base . '/' . $relatif;
        if (is_file($chemin)) {
            return $chemin;
        }
    }
    return null;
}

function nombre_en_lettres_fr($nombre) {
    $nombre = (int) str_replace([' ', ',', '.'], '', (string)$nombre);
    if ($nombre == 0) return 'ZERO';

    $unites  = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf',
                'dix', 'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize', 'dix-sept',
                'dix-huit', 'dix-neuf'];
    $dizaines = ['', 'dix', 'vingt', 'trente', 'quarante', 'cinquante',
                 'soixante', 'soixante', 'quatre-vingt', 'quatre-vingt'];

    $centaines_fr = function($n, $u, $d) use (&$centaines_fr) {
        $s = '';
        if ($n >= 100) {
            $c = intdiv($n, 100); $r = $n % 100;
            $s .= ($c == 1 ? 'cent' : $u[$c] . ' cent');
            if ($r == 0 && $c > 1) $s .= 's';
            elseif ($r > 0)        $s .= ' ' . $centaines_fr($r, $u, $d);
            return $s;
        }
        if ($n >= 20) {
            $dz = intdiv($n, 10); $un = $n % 10;
            if ($dz == 7 || $dz == 9) { $un += 10; $dz--; }
            $s .= $d[$dz];
            if ($dz == 8 && $un == 0) $s .= 's';
            if ($un > 0) { $liaison = ($un == 1 && $dz < 8) ? '-et-' : '-'; $s .= $liaison . $u[$un]; }
            return $s;
        }
        return $u[$n];
    };

    $s = '';
    if ($nombre < 0) { $s = 'moins '; $nombre = -$nombre; }
    $milliards = intdiv($nombre, 1000000000); $nombre %= 1000000000;
    $millions  = intdiv($nombre, 1000000);    $nombre %= 1000000;
    $milliers  = intdiv($nombre, 1000);       $reste   = $nombre % 1000;

    if ($milliards > 0) {
        $s .= ($milliards == 1 ? 'un milliard' : $centaines_fr($milliards, $unites, $dizaines) . ' milliards');
        if ($millions || $milliers || $reste) $s .= ' ';
    }
    if ($millions > 0) {
        $s .= ($millions == 1 ? 'un million' : $centaines_fr($millions, $unites, $dizaines) . ' millions');
        if ($milliers || $reste) $s .= ' ';
    }
    if ($milliers > 0) {
        $s .= ($milliers == 1 ? 'mille' : $centaines_fr($milliers, $unites, $dizaines) . ' mille');
        if ($reste) $s .= ' ';
    }
    if ($reste > 0) $s .= $centaines_fr($reste, $unites, $dizaines);

    return strtoupper($s) . ' FRANCS CFA';
}

function enc($str) {
    $str = (string)$str;
    $str = str_replace(
        ["\xC2\xAB", "\xC2\xBB", "\xC2\xB0", "\xE2\x80\x9C", "\xE2\x80\x9D",
         "\xE2\x80\x98", "\xE2\x80\x99", "\xE2\x80\x93", "\xE2\x80\x94"],
        [chr(171),    chr(187),    chr(176),   chr(171),      chr(187),
         "'",          "'",          '-',         '--'],
        $str
    );
    $result = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $str);
    return ($result !== false) ? $result : preg_replace('/[^\x00-\xFF]/', '?', $str);
}

// Convertit une valeur texte (« 15 000 », « 15000,50 »...) en nombre
function num_fr($v) {
    if ($v === null || $v === '') return 0.0;
    return (float) str_replace([' ', ','], ['', '.'], (string)$v);
}

// Total des pénalités rattachées à un loyer, filtré par état (En attente / Payer)
function exprSqlPenaliteParLoyer(string $loyer_col, string $etat): string {
    $etat_sql = $etat === 'Payer' ? "('Payer','payer','PAYER','Payé','payé','PAYE')" : "('En attente','en attente','EN ATTENTE','En Attente')";
    return "COALESCE((
        SELECT SUM(CAST(pe.montant AS UNSIGNED))
          FROM penalite pe
         WHERE pe.loyer = {$loyer_col}
           AND pe.etat IN {$etat_sql}
    ), 0)";
}

// Total d'une colonne du paiement (charge) : vide => 0, numérique => ce montant, liste d'ids => somme
function exprSqlTotalIds(
    string $colonne_outer,
    string $table_cible,
    string $col_id,
    string $col_montant,
    string $alias_table
): string {
    $c = $colonne_outer;
    $t = $table_cible;
    $i = $col_id;
    $m = $col_montant;
    $a = $alias_table;
    return "
        CASE
            WHEN {$c} IS NULL OR TRIM({$c}) = '' THEN 0
            WHEN {$c} REGEXP '^[0-9]+(\\\\.[0-9]+)?$' THEN CAST({$c} AS UNSIGNED)
            ELSE COALESCE(
                (SELECT SUM(CAST({$a}.{$m} AS UNSIGNED))
                   FROM {$t} {$a}
                  WHERE FIND_IN_SET({$a}.{$i}, {$c}) > 0),
                0
            )
        END
    ";
}

$expr_pen_attente = exprSqlPenaliteParLoyer('ly.numero', 'En attente');
$expr_pen_payer   = exprSqlPenaliteParLoyer('ly.numero', 'Payer');
$expr_chg         = exprSqlTotalIds('p.charge', 'charge_fixe_locataire', 'id', 'montant', 'cf');

// Insère ou met à jour le reçu dans la table recu_loyer (même logique que le web)
function insererOuMettreAJourRecu($pdo, $data) {
    $check = $pdo->prepare("SELECT id, etat, total_payer, total_nu,
                                   loyer_nu, loyer_payer, charges_nu, charges_payer
                            FROM recu_loyer WHERE id = ?");
    $check->execute([$data['numero']]);
    $existant = $check->fetch(PDO::FETCH_ASSOC);

    if ($existant) {
        $needsUpdate =
            ($existant['etat'] !== $data['etat'])
            || ((string)$existant['total_payer']   !== (string)$data['total_payer'])
            || ((string)$existant['total_nu']      !== (string)$data['total_nu'])
            || ((string)$existant['loyer_nu']      !== (string)$data['loyer_nu'])
            || ((string)$existant['loyer_payer']   !== (string)$data['loyer_payer'])
            || ((string)$existant['charges_nu']    !== (string)$data['charges_nu'])
            || ((string)$existant['charges_payer'] !== (string)$data['charges_payer']);

        if ($needsUpdate) {
            $update = $pdo->prepare("UPDATE recu_loyer 
                                     SET etat = ?, total_payer = ?, total_nu = ?,
                                         loyer_nu = ?, loyer_payer = ?,
                                         charges_nu = ?, charges_payer = ?
                                     WHERE id = ?");
            $update->execute([
                $data['etat'],
                $data['total_payer'],
                $data['total_nu'],
                $data['loyer_nu'],
                $data['loyer_payer'],
                $data['charges_nu'],
                $data['charges_payer'],
                $data['numero']
            ]);
        }
        return false;
    }

    $sqlRang = "SELECT COUNT(*) + 1 AS rang
                FROM loyer
                WHERE contrat = ? AND date_echeance < ?";
    $stmtRang = $pdo->prepare($sqlRang);
    $stmtRang->execute([$data['contrat'], $data['date_echeance']]);
    $row = $stmtRang->fetch(PDO::FETCH_ASSOC);
    $id_recu = $row['rang'] ?? 1;
    $numero_facture = date("YmdHis");
    $id = $data['numero'];

    $sql = "INSERT INTO recu_loyer (id, numero_facture, id_recu, contrat, local, locataire, mois, annee,
                                     loyer_nu, loyer_payer, charges_nu, charges_payer,
                                      date, etat)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        $id, $numero_facture, $id_recu, $data['contrat'], $data['local'], $data['locataire'],
        $data['mois'], $data['annee'],
        $data['loyer_nu'], $data['loyer_payer'],
        $data['charges_nu'], $data['charges_payer'],
        $data['date'], $data['etat']
    ]);
    return true;
}

// ------------------------------------------------------------
// PARAMÈTRES
// ------------------------------------------------------------
$matricule   = trim($_GET['matricule'] ?? '');
$loyerParam  = trim($_GET['loyer'] ?? '');
$numeroPaie  = trim($_GET['numero'] ?? '');

if ($matricule === '') {
    erreurTexte(400, "Matricule requis.");
}
if ($loyerParam === '' && $numeroPaie === '') {
    erreurTexte(400, "Loyer ou paiement requis.");
}

// ------------------------------------------------------------
// CONNEXION
// ------------------------------------------------------------
include "database/db.php";

try {

    // Loyer concerné : donné directement, ou retrouvé depuis le paiement
    $id_loyer = $loyerParam;
    if ($id_loyer === '') {
        $stmt = $pdo->prepare("SELECT id_loyer FROM paiement WHERE id_paiement = :id LIMIT 1");
        $stmt->bindParam(':id', $numeroPaie, PDO::PARAM_STR);
        $stmt->execute();
        $paie = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$paie) {
            erreurTexte(404, "Paiement introuvable.");
        }
        $id_loyer = $paie['id_loyer'];
    }

    // --------------------------------------------------------
    // MÊME REQUÊTE QUE LE WEB + vérification : le loyer appartient au matricule
    // --------------------------------------------------------
    $sql = "SELECT ly.numero, ly.mois, ly.annee, ly.avance, ly.montant, ly.reste, ly.etat,
                   ly.date_echeance, ly.code_mois,
                   l.nom_prenom, l.sexe, l.telephone, l.whatsapp, l.profession,
                   l.matricule AS loc_matricule,
                   lo.intitule AS local_intitule, lo.nombre_piece, lo.code AS local_code,
                   m.intitule AS mandat_intitule, m.quartier, m.ville, m.ilot, m.lot, m.numero AS mandat_num,
                   c.numero AS contrat_num, c.penalite, c.loyer_nu AS contrat_loyer_nu,
                   c.modele, c.periodicite_loyer, c.date_entree, c.date_sortie,
                   p.id_paiement, p.date_paiement, p.montant AS montant_paye,
                   p.penalite AS penalite_ref, p.charge AS charge_ref,
                   p.mode_reglement, p.numero_reglement, p.recu_de, p.caisse, p.saisi_par,
                   rl.id AS recu_id, rl.id_recu AS recu_numero, rl.numero_facture,
                   u.nom_prenom AS caissiere, u.matricule,
                   ($expr_pen_attente) AS total_penalite_attente,
                   ($expr_pen_payer)   AS total_penalite_payer,
                   ($expr_chg)         AS total_charge
            FROM loyer ly
            JOIN locataire l  ON l.matricule = ly.locataire
            JOIN contrat c    ON c.numero    = ly.contrat
            JOIN local lo     ON lo.code     = c.local
            JOIN mandat m     ON m.numero    = lo.mandat
            LEFT JOIN paiement p ON p.id_loyer = ly.numero AND p.etat IN ('Succes','valide')
            LEFT JOIN recu_loyer rl ON rl.id = ly.numero
            LEFT JOIN utilisateur u ON u.matricule = p.saisi_par
            WHERE ly.numero = :id
              AND ly.locataire = :mat
            ORDER BY p.date_paiement DESC
            LIMIT 1";

    $stmt = $pdo->prepare($sql);
    $stmt->bindParam(':id', $id_loyer, PDO::PARAM_STR);
    $stmt->bindParam(':mat', $matricule, PDO::PARAM_STR);
    $stmt->execute();
    $data = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$data) {
        erreurTexte(404, "Reçu introuvable pour ce locataire.");
    }

    // --------------------------------------------------------
    // CALCULS DES MONTANTS (identiques au web)
    // --------------------------------------------------------
    // Loyer NU = montant du loyer dû
    $loyer_nu_val = num_fr($data['montant']);

    // Loyer payé = montant du paiement (repli sur le loyer dû si absent)
    $loyer_paye = num_fr($data['montant_paye']);
    if ($loyer_paye <= 0) {
        $loyer_paye = $loyer_nu_val;
    }

    // Pénalités : "En attente" (tableau horizontal) et "Payer" (tableau vertical)
    $penalite_attente = (float) ($data['total_penalite_attente'] ?? 0);
    $penalite_payer   = (float) ($data['total_penalite_payer']   ?? 0);
    $penalite_num     = $penalite_attente + $penalite_payer;

    // Charges
    $charge_num = (float) ($data['total_charge'] ?? 0);

    // Total dû = loyer + toutes les pénalités + charge
    $total_du_val = $loyer_nu_val + $penalite_num + $charge_num;

    // Total payé = loyer payé + pénalité payée + charge
    $total_paye = $loyer_paye + $penalite_payer + $charge_num;

    // Insertion / mise à jour du reçu
    $dataRecu = [
        'numero'        => $data['numero'],
        'contrat'       => $data['contrat_num'],
        'local'         => $data['local_code'],
        'locataire'     => $data['loc_matricule'],
        'mois'          => $data['mois'],
        'annee'         => $data['annee'],
        'date_echeance' => $data['date_echeance'],
        'loyer_nu'      => (string) $loyer_nu_val,
        'loyer_payer'   => (string) $loyer_paye,
        'charges_nu'    => (string) $charge_num,
        'charges_payer' => (string) $charge_num,
        'total_nu'      => (string) $total_du_val,
        'total_payer'   => (string) $total_paye,
        'date'          => !empty($data['date_paiement']) ? $data['date_paiement'] : date('Y-m-d'),
        'etat'          => $data['etat']
    ];

    $nouveau = insererOuMettreAJourRecu($pdo, $dataRecu);

    if ($nouveau || empty($data['recu_id'])) {
        $stmt->execute();
        $data = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // --------------------------------------------------------
    // VARIABLES D'AFFICHAGE
    // --------------------------------------------------------
    $civilite        = ($data['sexe'] === 'Feminin') ? 'Madame' : (($data['sexe'] === 'Masculin') ? 'Monsieur' : '');
    $montant_fmt     = number_format($total_paye, 0, ',', ' ');
    $montant_lettres = nombre_en_lettres_fr($total_paye);
    $date_recu       = !empty($data['date_paiement']) ? date('d/m/Y', strtotime($data['date_paiement'])) : date('d/m/Y');

    $etat_raw = strtolower(trim($data['etat'] ?? ''));
    $etat_labels = [
        'payer'      => 'PAYER',
        'en attente' => 'EN ATTENTE',
        'partiel'    => 'PARTIEL',
        'en retard'  => 'EN RETARD',
    ];
    $etat_label = $etat_labels[$etat_raw] ?? strtoupper((string)($data['etat'] ?? ''));

    // INFOS SOCIÉTÉ
    $entreprise = [
        'nom'                  => 'SIDNEY ESPACE Sarl',
        'etablissement'        => 'SIDNEY ESPACE',
        'gerant'               => 'BAKAYOKO YACOUBA',
        'references_bancaires' => 'CI93 CI05 9020 0212 2585 1070 0161',
        'rccm'                 => 'CI-BKE-01-2023-M-01535',
        'ncc'                  => '2105300 P',
        'agrement'             => "23-00102/MCLU/DGL.CV/CAPPI/ogla du 11 Octobre 2023",
        'email'                => 'infos@sidneyespace.com',
        'contact'              => '01 01 51 30 30',
    ];

    // --------------------------------------------------------
    // RESSOURCES : FPDF, QR code, logo
    // --------------------------------------------------------
    $fpdf_path = trouverFichier('libraries/fpdf/fpdf.php', CHEMIN_FPDF);
    if (!$fpdf_path) {
        erreurTexte(500, "FPDF introuvable. Renseignez CHEMIN_FPDF dans recu.php.");
    }
    require_once $fpdf_path;

    $qr_lib    = trouverFichier('libraries/phpqrcode/qrlib.php', CHEMIN_QR);
    $logo_path = trouverFichier('assets/logo.png', CHEMIN_LOGO);

    // CLASSE PDF
    class RecuPDF extends FPDF {
        function Header() {}
        function Footer() {
            $this->SetY(-14);
            $this->SetDrawColor(200, 200, 200);
            $this->Line($this->lMargin, $this->GetY(), $this->GetPageWidth() - $this->rMargin, $this->GetY());
            $this->Ln(1.5);
            $this->SetFont('Arial', 'I', 7.5);
            $this->SetTextColor(120, 120, 120);
            $this->Cell(0, 4, enc('Document généré automatiquement - ' . 'SIDNEY ESPACE Sarl'), 0, 0, 'L');
            $this->Cell(0, 4, 'Page ' . $this->PageNo(), 0, 0, 'R');
            $this->SetTextColor(0, 0, 0);
        }
    }

    // CRÉATION DU PDF
    $pdf = new RecuPDF('P', 'mm', 'A4');
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 22);
    $pdf->AddPage();

    $lm = 15;
    $pw = $pdf->GetPageWidth() - $lm - 15;

    $colLeftW  = 57;
    $colGap    = 5;
    $colRightW = $pw - $colLeftW - $colGap;
    $xRight    = $lm + $colLeftW + $colGap;
    $yTop      = $lm;

    // BLOC "INFORMATIONS DE L'ENTREPRISE"
    $boxH = 27;
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->Rect($lm, $yTop, $colLeftW, $boxH);
    $pdf->SetXY($lm + 3, $yTop + 2.5);
    $pdf->SetFont('Arial', '', 12);
    $pdf->Cell($colLeftW - 6, 6, enc($entreprise['nom']), 0, 2, 'L');
    $pdf->SetX($lm + 3);
    $pdf->SetFont('Arial', '', 7.5);
    $pdf->MultiCell($colLeftW - 6, 3.8, enc(
        "RCCM : " . $entreprise['rccm'] . "\n" .
        "NCC : " . $entreprise['ncc'] . "\n" .
        "Agrément N° : 23-00102/MCLU/DGL.CV/\n CAPPI/ogla du 11 Octobre 2023"
    ), 0, 'L');

    $yGauche = $yTop + $boxH + 9;
    $pdf->SetXY($lm, $yGauche);
    $lignesGauche = [
        'Références bancaires' => $entreprise['references_bancaires'],
        'Établissement'        => $entreprise['etablissement'],
        'Contact '             => $entreprise['contact'],
        'Mail'                 => $entreprise['email'],
        'Agence'               => $data['ville'] ?: '—',
        'Caissièr(e)'          => $data['caissiere'] ?: '-',
        'Date de paiement'     => $date_recu,
    ];
    $wLabelG = 46;
    foreach ($lignesGauche as $label => $valeur) {
        $pdf->SetX($lm);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell($wLabelG, 5.5, enc($label . ' :'), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell($colLeftW - $wLabelG, 5.5, enc($valeur), 0, 1, 'L');
    }
    $yGaucheFin = $pdf->GetY();

    // COLONNE DROITE
    $pdf->SetXY($xRight, $yTop);
    $pdf->SetFont('Arial', '', 12);
    $pdf->Cell($colRightW, 6, enc('REÇU DE LOYER Nº ' . $data['recu_numero']), 0, 2, 'R');
    $pdf->Ln(5);
    $pdf->SetX($xRight);
    $pdf->SetFont('Arial', '', 9);
    $pdf->Cell($colRightW, 5, enc('REÇU DE PAIEMENT Nº ' . ($data['numero_facture'] ?? 'N/A')), 0, 2, 'R');
    $pdf->Ln(0);

    $qrY       = $pdf->GetY();
    $qr_size   = 24;
    $logo_size = 24;

    // URL ouverte par le QR code (page web de détail du reçu)
    $qr_url  = URL_DETAIL_RECU . '?id=' . $data['numero_facture'];
    $qr_temp = sys_get_temp_dir() . '/qr_' . uniqid() . '.png';

    // Logo (à droite)
    $xLogo = $xRight + $colRightW - $logo_size;
    if ($logo_path) {
        $pdf->Image($logo_path, $xLogo, $qrY, $logo_size, $logo_size);
        $pdf->SetXY($xLogo, $qrY + $logo_size + 2);
        $pdf->SetFont('Arial', 'I', 7.5);
        $pdf->Cell($logo_size, 4, enc('Facture électronique'), 0, 0, 'C');
    }

    // QR code (à gauche du logo)
    $xQr = $xLogo - $qr_size - 10;
    if ($qr_lib) {
        require_once $qr_lib;
        QRcode::png($qr_url, $qr_temp, QR_ECLEVEL_L, 8);
        $pdf->Image($qr_temp, $xQr, $qrY, $qr_size, $qr_size, 'PNG');
        @unlink($qr_temp);
    } else {
        $pdf->SetXY($xQr, $qrY);
        $pdf->SetFont('Arial', 'I', 7);
        $pdf->Cell($qr_size, 5, enc('QR non généré'), 0, 1, 'C');
    }

    // Bloc Locataire
    $yLoc = $qrY + max($qr_size, $logo_size) + 4 + 6;
    $pdf->SetXY(120, $yLoc);
    $pdf->SetFont('Arial', 'B', 9);
    $pdf->Cell(100, 6, enc('LOCATAIRE'), 0, 2, 'L');

    $lignesLocataire = [
        'Nom'              => trim($civilite . ' ' . $data['nom_prenom']),
        'Téléphone'        => $data['telephone'] ?: '—',
        'Local'            => $data['local_intitule'],
        'Adresse'          => $data['quartier'] . ' - ' . $data['ville'],
        'Fin Contrat'      => $data['date_sortie'],
        'Mode de paiement' => $data['mode_reglement'],
    ];
    foreach ($lignesLocataire as $label => $valeur) {
        $pdf->SetX(120);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(28, 5.5, enc($label . ' :'), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 7);
        $pdf->Cell(100, 5.5, enc($valeur), 0, 1, 'L');
    }
    $yDroiteFin = $pdf->GetY();

    // --------------------------------------------------------
    // TABLEAU HORIZONTAL : Loyer NU + Pénalité (En attente) + Charges + Payé + Reste
    // --------------------------------------------------------
    $yTable = max($yGaucheFin, $yDroiteFin) + 8;
    $pdf->SetY($yTable);
    $pdf->SetX($lm);

    $headers = ['Période', 'Loyer NU', 'Pénalité (En attente)', 'Charges', 'État', 'Payé', 'Reste'];
    $widths  = [30, 24, 28, 24, 20, 28, 26]; // total = 180 mm

    $pdf->SetFont('Arial', '', 8);
    $pdf->SetFillColor(230, 230, 230);
    foreach ($headers as $i => $h) {
        $pdf->Cell($widths[$i], 9, enc($h), 1, 0, 'C', true);
    }
    $pdf->Ln();

    $reste_num = num_fr($data['reste']);
    $reste_aff = $reste_num > 0 ? number_format($reste_num, 0, ',', ' ') : '0';

    $row = [
        ucfirst($data['mois']) . ' ' . $data['annee'],
        number_format($loyer_nu_val, 0, ',', ' '),
        number_format($penalite_attente, 0, ',', ' '),
        number_format($charge_num,   0, ',', ' '),
        $etat_label,
        $montant_fmt,
        $reste_aff,
    ];
    $pdf->SetX($lm);
    $pdf->SetFont('Arial', '', 9);
    foreach ($row as $i => $val) {
        $pdf->Cell($widths[$i], 9, enc($val), 1, 0, 'C');
    }
    $pdf->Ln(9);

    // --------------------------------------------------------
    // TOTAUX VERTICAUX : LOYER PAYÉ + PÉNALITÉ (Payer) + CHARGES = TOTAL PAYÉ
    // --------------------------------------------------------
    $totalBoxWidth = 54;
    $wValTot       = 26;
    $wLabelTot     = $totalBoxWidth - $wValTot;
    $xTot          = $lm + $pw - $totalBoxWidth;

    $totaux = [
        ['LOYER PAYÉ', number_format($loyer_paye, 0, ',', ' ') . ' FCFA'],
    ];
    if ($penalite_payer > 0) {
        $totaux[] = ['PÉNALITÉ PAYÉE', number_format($penalite_payer, 0, ',', ' ') . ' FCFA'];
    }
    if ($charge_num > 0) {
        $totaux[] = ['CHARGES', number_format($charge_num, 0, ',', ' ') . ' FCFA'];
    }
    $totalPaye = ['TOTAL PAYÉ', $montant_fmt . ' FCFA'];

    foreach ($totaux as $t) {
        $pdf->SetXY($xTot, $pdf->GetY());
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell($wLabelTot, 7, enc($t[0]), 1, 0, 'R');
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell($wValTot, 7, enc($t[1]), 1, 1, 'C');
    }
    $pdf->SetXY($xTot, $pdf->GetY());
    $pdf->SetFont('Arial', '', 10);
    $pdf->SetFillColor(235, 235, 235);
    $pdf->Cell($wLabelTot, 8, enc($totalPaye[0]), 1, 0, 'R', true);
    $pdf->Cell($wValTot, 8, enc($totalPaye[1]), 1, 1, 'C', true);

    $pdf->Ln(20);

    // RÉSUMÉ DU REÇU
    $pdf->SetX($lm);
    $pdf->SetFillColor(245, 245, 245);
    $wResume = $pw * 0.9;
    $pdf->SetFont('Arial', 'I', 9);
    $pdf->Cell($wResume, 9, enc('Arrêté le présent reçu à la somme de : ' . $montant_lettres), 1, 0, 'L', true);
    $pdf->Ln(18);

    // MENTION LÉGALE
    $pdf->SetX($lm);
    $pdf->SetFont('Arial', 'I', 8);
    $mention = "Le paiement de la présente n'emporte pas de présomption de paiement des termes antérieurs. "
             . "Cette quittance ou ce reçu annule tous les reçus qui auraient pu être donnés pour acompte versé sur le présent terme. "
             . "En cas de congé précédemment donné, cette quittance ou ce reçu représenterait l'indemnité d'occupation et ne saurait être considéré comme un titre d'occupation sous réserve d'encaissement. "
             . "Numéro de reçu : " . ($data['recu_numero'] ?? 'N/A');
    $pdf->MultiCell($pw, 4.5, enc($mention), 0, 'J');
    $pdf->Ln(10);

    // SORTIE
    $filename = 'Recu_Loyer_' . $data['mois'] . '_' . $data['annee'] . '_(' . $data['nom_prenom'] . ').pdf';
    while (ob_get_level() > 0) { ob_end_clean(); }
    $pdf->Output('I', $filename);
    exit;

} catch (Throwable $e) {
    erreurTexte(500, "Erreur lors de la génération du reçu.");
}