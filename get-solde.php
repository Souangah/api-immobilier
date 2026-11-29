<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
$mat = $_GET['matricule']?? '';
$pdo = new PDO('mysql:host=localhost;dbname=u339515146_DemoImmobilier;charset=utf8mb4','u339515146_demoimmobilier','Demo_Immobilier01@!', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$stmt = $pdo->prepare("SELECT solde_compte FROM locataire WHERE matricule=:mat LIMIT 1");
$stmt->bindParam(":mat",$mat);
$stmt->execute();
$row = $stmt->fetch();
echo json_encode(["success"=>true, "solde"=> floatval($row['solde_compte']?? 0)]);