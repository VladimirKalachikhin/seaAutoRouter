<?php
/**/
/*/ Этот код выполнится перед КАЖДЫМ запросом к любому файлу
$allowedOrigins = ['http://localhost:3000'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
/*/
header("Access-Control-Allow-Origin: *");
header('Vary: Origin');
return false;	// это обязательно нужно, чтобы дальше выполнялся собственно скрипт
?>
