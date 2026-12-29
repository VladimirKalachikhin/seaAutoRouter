<?php
/*
getTile($tileNum)	Получает/создаёт псевдо-DEM картинку, но не возвращает её, а записывает в глобальный массив
prepareTiles($tiles,$mapName,$DEMzoom,$options=array()) Запускает создание псевдо-DEM тайлов $tiles, если их ещё нет
*/
function getTile($tileNum){
/* Получает/создаёт псевдо-DEM картинку, но не возвращает её, а записывает в глобальный массив
$tileNum - строка x:y 
*/
// $mapName глобальна потому, что название карты вообще нигде не нужно, а getTile вызывается и глубоко, и таскать
// туда $mapName через параметры - лишнее.
global $tilesCache,$GaladrielCacheURI,$mapName,$DEMzoom,$currentOptions,$phpCLIexec,$ttl;

$mapInfo = json_decode(@file_get_contents("$GaladrielCacheURI/cacheControl.php?getMapInfo=$mapName",false),true);
//echo "[getTileFromGC] mapInfo:"; print_r($mapInfo); echo "\n";
if(!$mapInfo){	// такой карты нет
	// Надо создать файл описания карты
	// Передаём currentOptions как clientData просто чтобы не таскать это через командные строки.
	// Ибо currentOptions нужно для создания тайла в процедуре, аналогичной tilefromsource.php, а то, что
	// это делает вместо tilefromsource.php - всё равно прочитает файл описания карты.
	// Ну и типа оно же clientData, ведь правда?
	// "getURL": true потому что для получения тайла из хранилища мы хотим использовать стандартную
	// функцию getTileFromFile, а она хочет наличия getURL.
	$mapDescription = '{"notForHumanUse":true,
	"humanName":{
		"en":"seaAutoRouter data for '.$mapName.'"
	},
	"ttl":'.$ttl.',
	"minZoom":'.$DEMzoom.',
	"maxZoom":'.$DEMzoom.',
	"getURL": true,
	"clientData":'.json_encode($currentOptions,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).',
	"requestOptions":{
		"getFromSourceProc":"pseudoDEMtilefromsource.php"
	}
}';
	//echo "$GaladrielCacheURI/cacheControl.php?createMap=$mapName&variables=".urlencode($mapDescription)."\n"; exit;
	// Вообще, можно не спрашивать, а сразу посылать createMap: если карта есть, она не будет создана снова, а вернётся getMapInfo от существующей.
	$mapInfo = json_decode(file_get_contents("$GaladrielCacheURI/cacheControl.php?createMap=$mapName&variables=".urlencode($mapDescription),false),true);
	//echo "[getTileFromGC] mapInfo:"; print_r($mapInfo); echo "\n";
	if(!$mapInfo){	// что-то пошло не так
		error_log("[getTileFromGC] Error creating the map description file for the map $mapName");
		return false;
	};
};
sscanf($tileNum, "%d:%d", $tileX, $tileY);
$pseudoDEMfile = "$GaladrielCacheURI/tiles.php?z={$DEMzoom}&x={$tileX}&y={$tileY}&r={$mapName}&options=";
//echo "[getTileFromGC] Получение псевдо-DEM тайла $pseudoDEMfile\n";
$img = file_get_contents($pseudoDEMfile,false); 	// 
if(!$img){
	error_log("[getTileFromGC] ERROR: Couldn't create the pseudo DEM tile $pseudoDEMfile");
	exit(7);	// При невозможности создать - пусть всё обламывается
	//return false;
};
//echo "[getTileFromGC] Получено ".mb_strlen($img,'8bit')." байт\n";

$tilesCache[$tileNum]['img'] = imagecreatefromstring($img);
// Не будем проверять успешность импорта картинки, ибо там png, и должно.
//echo "[getTileFromGC] tilesCache[$tileNum]: "; print_r($tilesCache[$tileNum]); echo "\n"; exit();
return true;
}; // end function getTileFromGC


function prepareTiles($tiles,$mapName,$DEMzoom,$options=array()){
/* Запускает создание псевдо-DEM тайлов $tiles, если их ещё нет 
$tiles = array($x,$y)
*/
global $GaladrielCacheURI;
$XYs = '';
foreach($tiles as $tileKey){
	sscanf($tileKey, "%d:%d", $tileX, $tileY);
	$XYs .= "$tileX,$tileY\n";
};
$req = "$GaladrielCacheURI/cacheControl.php?loaderJob=$mapName.$DEMzoom&xys=".urlencode($XYs);
$res = json_decode(file_get_contents($req),true);
if(!$res){
	error_log("[prepareTiles] ERROR: Couldn't create dowload job for pseudo-DEM tiles");
	exit(0);	// Но это, в общем, не критично? Когда тайл потребуется, может оно и?
};
}; // end function prepareTiles
?>
