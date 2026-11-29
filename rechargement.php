<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
if($_SERVER['REQUEST_METHOD'] == 'OPTIONS'){ exit; }

$input = json_decode(file_get_contents("php://input"), true);
$montantPaye = intval($input['montant'] ?? 0);
$locataire = $input['locataire'] ?? '';

if($montantPaye < 1){
  echo json_encode(["success"=>false, "message"=>"Montant minimum 1000"]);
  exit;
}

$id_paiement = "RCH" . date("YmdHis") . rand(100,999);
$date = date('Y-m-d');
$heure = date('H:i:s');
$mode = "wave";
$etat = "En attente";

try {
  $pdo = new PDO(
      'mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4',
      'u339515146_demoimmobilier',
      'Demo_Immobilier01@!',
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
  );

  // Requête en bindParam
  $stmt = $pdo->prepare("INSERT INTO rechagement (rechargement_id, locataire, montant, mode_reglement, date, heure, etat) VALUES (:id, :loc, :montant, :mode, :date, :heure, :etat)");
  
  $stmt->bindParam(':id', $id_paiement, PDO::PARAM_STR);
  $stmt->bindParam(':loc', $locataire, PDO::PARAM_STR);
  $stmt->bindParam(':montant', $montantPaye, PDO::PARAM_STR);
  $stmt->bindParam(':mode', $mode, PDO::PARAM_STR);
  $stmt->bindParam(':date', $date, PDO::PARAM_STR);
  $stmt->bindParam(':heure', $heure, PDO::PARAM_STR);
  $stmt->bindParam(':etat', $etat, PDO::PARAM_STR);
  
  $stmt->execute();

  // 3. Appel API Wave
  $waveApiKey = "wave_ci_prod_VUL28uJjZT0S3RXB5Ya0jXtWtzl9Rbk58YfVduX59n3MwJkppBqCkuPR8mQYoa5Ba5PY9Ql357U4T8i3OSbBmamjYBPPYtV2Aw";

  $curl = curl_init();
  curl_setopt_array($curl, [
    CURLOPT_URL => "https://api.wave.com/v1/checkout/sessions",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_CUSTOMREQUEST => "POST",
    CURLOPT_POSTFIELDS => json_encode([
      "amount" => $montantPaye,
      "currency" => "XOF",
      "error_url" => "https://sidneyespace.net/paiement/echec.php?numero=$id_paiement",
      "success_url" => "https://sidneyespace.net/paiement/succes.php?numero=$id_paiement"
    ]),
    CURLOPT_HTTPHEADER => [
      "Authorization: Bearer $waveApiKey",
      "Content-Type: application/json"
    ],
  ]);

  $response = curl_exec($curl);
  $err = curl_error($curl);
  curl_close($curl);
  
  $responseData = json_decode($response, true);

  if (!empty($responseData['wave_launch_url'])) {
      echo json_encode([
          'success' => true,
          'wave_launch_url' => $responseData['wave_launch_url'],
          'id_paiement' => $id_paiement
      ]);
  } else {
      echo json_encode([
        'success' => false, 
        'message' => 'Erreur Wave', 
        'wave_response'=>$responseData, 
        'curl_error'=>$err, 
        'raw'=>$response
      ]);
  }

} catch(Exception $e){
  echo json_encode(["success"=>false, "message"=>$e->getMessage()]);
}