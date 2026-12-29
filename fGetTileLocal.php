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
global $tilesCache,$tileCacheDir,$mapName,$DEMzoom,$S57zoom,$currentOptions,$phpCLIexec,$ttl;
sscanf($tileNum, "%d:%d", $tileX, $tileY);
$pseudoDEMfile = "{$tileCacheDir}/{$mapName}/{$DEMzoom}/{$tileX}/{$tileY}.png";
clearstatcache(true,$pseudoDEMfile);
$options = json_encode($currentOptions,JSON_UNESCAPED_UNICODE);
$execSTR = "$phpCLIexec getTile.php -x $tileX -y $tileY --options='$options'  2>&1";	// ждать
clearstatcache(true,$pseudoDEMfile);
if(!$mtime=@filemtime($pseudoDEMfile)){
	error_log("[getTileLocal] Псевдо-DEM тайла $pseudoDEMfile нет, создаём.");
	for($i=0;$i<60;$i++){	// ну за 30-то секунд кто-то там скачает тайл? Авотхрен: .mbtiles от OpenDataCharts можно скачивать и минуту.
		//error_log("[getTileLocal] Попытка $i. Запускаем создание псевдо-DEM файла");
		$ret = exec($execSTR,$output,$result_code);
		//error_log("[getTileLocal] Попытка $i. Создание псевдо-DEM файла завершилось с кодом $result_code");
		switch($result_code){
		case 0:	// тайл создался успешно
			break 2;
		case 20:	// тайл уже создаётся
			sleep(1);
			clearstatcache(true,$pseudoDEMfile);
			if(file_exists($pseudoDEMfile)) break 2;
			break;
		default:	// что-то пошло не так
			error_log("[getTileLocal] ERROR: The getTile.php couldn't get the pseudo DEM tile $pseudoDEMfile with code $result_code, this run as: $execSTR");
			return false;
		};
	};
	error_log("... создали.");
}
else {	// Псевдо-DEM тайл есть.
	if((time()-$ttl)>$mtime){	// но он протух
		error_log("[getTileLocal] Псевдо-DEM тайл $pseudoDEMfile протух, запускаем создание нового.");
		$ret = exec($execSTR.' &',$output,$result_code);	// запустить создание нового, не ждать результата
	};
};
clearstatcache(true,$pseudoDEMfile);
$img = file_get_contents($pseudoDEMfile,false); 	// 
if(!$img){
	error_log("[getTileLocal] ERROR: Couldn't create the pseudo DEM tile $pseudoDEMfile");
	exit(7);	// При невозможности создать - пусть всё обламывается
	//return false;
};
//echo "[getTileLocal] Получено ".mb_strlen($img,'8bit')." байт\n";
$tilesCache[$tileNum]['img'] = imagecreatefromstring($img);
// Не будем проверять успешность импорта картинки, ибо там png, и должно.
//echo "[getTileLocal] tilesCache[$tileNum]: "; print_r($tilesCache[$tileNum]); echo "\n"; exit();
return true;
}; // end function getTileLocal


function prepareTiles($tiles,$mapName,$DEMzoom,$options=array()){
/* Запускает создание псевдо-DEM тайлов $tiles, если их ещё нет 
$tiles = array($x,$y)
*/
global $tileCacheDir,$phpCLIexec;
foreach($tiles as $tileKey){
	sscanf($tileKey, "%d:%d", $tileX, $tileY);
	$pseudoDEMfile = "{$tileCacheDir}/$mapName/{$DEMzoom}/{$tileX}/{$tileY}.png";
	//echo "Нужен тайл $tileKey $pseudoDEMfile\n";
	clearstatcache(true,$pseudoDEMfile);
	if(file_exists($pseudoDEMfile)) continue;
	$options = json_encode($options,JSON_UNESCAPED_UNICODE);
	//echo "Запускаем создание $tileKey\n";
	exec("$phpCLIexec getTile.php -x $tileX -y $tileY --options='$options' > /dev/null 2>&1 &");	// не ждать
};
}; // end function prepareTiles
?>
