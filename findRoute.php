<?php ob_start();
/* Ищет путь между двумя точками, указанными географическими координатами $fromGeo,$toGeo

Параметры: 
$fromGeo,$toGeo - координаты в формате array('lat'=>real,'lon'=>real)
$currentOptions
$algorithm

Возвращает json - массив координат в порядке от $fromGeo к $toGeo.

Коды возврата:
0
1	unknown error
2	not well-formed gpx
3	not well-formed json
4	no rte found in gpx
5	couldn't get the DEM file
6	couldn't get the vmt file
7	couldn't get the pseudo DEM file
10	route not found
11	start point is unsafe
12	finish point is unsafe
20	already run

php findRoute.php --from='{"lat":"59.382709","lon":"18.28331"}' --to='{"lat":"59.46671","lon":"18.491364"}' --options='{"DEMtilesSource":"http:\/\/192.168.10.10\/tileproxy\/tiles.php?z={z}&x={x}&y={y}&r=openwaters.DEM","DEMtileSize":512,"DEMzoom":12,"S57tilesSource":"http:\/\/192.168.10.10\/tileproxy\/tiles.php?z={z}&x={x}&y={y}&r=skippo","S57zoom":13,"safetyRadius":50,"shallowDepth":5,"verticalClearance":13,"tileCacheDir":"tiles","phpCLIexec":"php"}'

Закатывать всё в base64 необходимо для корректной работы IRun(), потому что grep, который там внутри,
сломается на специальных символах типа {}, и IRun() не сработает.
Теперь там grep нет, и всё работает, но возможность base64 оставим.
*/
ini_set('error_reporting', E_ALL & ~E_NOTICE & ~E_STRICT & ~E_DEPRECATED);
// следует ещё отключить WARNING и убрать из кода @, но это неудобно
//ini_set('error_reporting', E_ALL & ~E_STRICT & ~E_DEPRECATED);
chdir(__DIR__); // задаем директорию выполнение скрипта

require 'fGeodesy.php';
require 'fCommon.php'; 	// 
require 'params.php'; 	// Пользовательские умолчальные значения. Считаем, что там есть строго всёю
extract($defaultOptions);	// 
if(!@$systemOptions['findRouteAlgorithm']) $systemOptions['findRouteAlgorithm'] = 'realFindRoute.php';
if(!@$systemOptions['phpCLIexec']) $systemOptions['phpCLIexec'] = trim(explode(' ',trim(shell_exec("ps -p ".(getmypid())." -o command=")))[0]);	// из PID системной командой получаем командную строку и берём первый отделённый пробелом элемент. Считаем, что он - команда запуска php. Должно работать и в busybox.
extract($systemOptions);	// 
define('SQRT2', 1.41421356237);

$sightCount = 0; $realSightCount = 0;	// FOR TEST

$clioptions = getopt("",array('from:','to:','options:','algorithm:'));
//echo "clioptions: "; print_r($clioptions); echo "\n"; exit;
if(!$clioptions) {
	echo "
Find path between from and to arguments.
Usage:
php findRoute.php  --from='{\"lat\":real,\"lon\":real}' --to='{\"lat\":real,\"lon\":real}' [--options=string] [--algorithm=filename.php]

options - string with configuration file name, or json string of parameters as {\"key\":\"value\"} or base64_encode of json string.
The configuration file must be a json valid file.
\n"
	;
	exit(32);
};
if($clioptions['from'][0]!='{') $clioptions['from'] = base64_decode($clioptions['from'],true);
if($clioptions['to'][0]!='{') $clioptions['to'] = base64_decode($clioptions['to'],true);
if(isset($clioptions['options'])){
	if($clioptions['options'][0]!='{') $clioptions['options'] = base64_decode($clioptions['options'],true);
};
//
require('fIRun.php'); 	// 
if(IRun()){
	error_log("findRoute.php - The route between {$clioptions['from']} and {$clioptions['to']} is processing now.");
	exit(20);
};
//
$fromGeo = json_decode($clioptions['from'],true);
$toGeo = json_decode($clioptions['to'],true);
if(!$fromGeo or !$toGeo){
	error_log("findRoute.php - no endpoints geted.");
	exit(2);
};
//
if(@$clioptions['algorithm']) $findRouteAlgorithm = $clioptions['algorithm'];
require $findRouteAlgorithm; 	// 

$currentOptions = json_decode(@$clioptions['options'],true);
if($currentOptions) extract($currentOptions,EXTR_IF_EXISTS | EXTR_OVERWRITE);	// переписываем умолчалные указанными.
$DEMtilesSource = html_entity_decode($DEMtilesSource);
$S57tilesSource = html_entity_decode($S57tilesSource);
// Организуем своё имя кеша псевдоDEM тайлов для получившегося конфига,
// для чего сперва соберём текущий конфиг обратно в массив, а потом получим его хеш.
$currentOptions = array();
foreach($defaultOptions as $key=>$value){
	$currentOptions[$key] = $$key;	// т.е., = значению переменной, имя которой в $key
};
$optHash = hash('crc32b',serialize($currentOptions));
$tileCacheDir = "$tileCacheDir/$optHash";
error_log("Data cache for this config is $tileCacheDir");

// тайлы DEM, полученные из внешнего источника, ключ - строка номера тайла масштаба $DEMzoom
// $tilesCache["$x:$y"]['img'] - img - это уже объект DG
// $tilesCache[$tileNum]['pointCosts'][$point] = float - кеш стоимости прохождения точек этого тайла
$tilesCache = array();	

$pixelResolution = pixResolution($fromGeo['lat'],$DEMzoom,$DEMtileSize);	// fGeodesy.php
$safetyRadiusPIX = (int)round($safetyRadius/$pixelResolution);	// минимально допустимое расстояние до запрещенной точки (в единицах шага сетки)

//print_r($fromGeo); print_r($toGeo); echo "\n";
$fromInGlobalPixels = geoToGlobalPixels($fromGeo,$DEMzoom,$DEMtileSize);	// fGeodesy.php
$toInGlobalPixels = geoToGlobalPixels($toGeo,$DEMzoom,$DEMtileSize);
if(!isNodeSafe($fromInGlobalPixels['x'],$fromInGlobalPixels['y'])) {
	error_log("The point 'from' is located in unsafe places.");
	exit(10);
};
if(!isNodeSafe($toInGlobalPixels['x'],$toInGlobalPixels['y'])) {
	error_log("The point 'to' is located in unsafe places.");
	exit(10);
};

// Подсчет количества возможно затронутых тайлов и запуск их создания (не получения)
// Прямоугольник тайлов - слишком много?
// Пересекаемые линией тайлы
$tiles = array_keys(tilesByStretch(array('from'=>$fromGeo,'to'=>$toGeo),$DEMzoom,$DEMtileSize));	// 'x:y'=>['x'=>,'y'=>]
//error_log("Линия пересекает " . count($tiles) . " тайлов.");
//echo "Понадобятся тайлы tiles:";print_r($tiles);echo "\n"; exit;
// Мы считаем, что и начальная и конечная точки ранее были проверены на допустимость, т.е.,
// тайлы, в которых они находятся, уже созданы. Поэтому просто запускаем создание остальных
foreach($tiles as $tileKey){
	sscanf($tileKey, "%d:%d", $tileX, $tileY);
	$pseudoDEMfile = "{$tileCacheDir}/{$DEMzoom}/{$tileX}/{$tileY}.png";
	//echo "Нужен тайл $tileKey $pseudoDEMfile\n";
	clearstatcache(true,$pseudoDEMfile);
	if(file_exists($pseudoDEMfile)) continue;
	$options = json_encode($currentOptions,JSON_UNESCAPED_UNICODE);
	//echo "Запускаем создание $tileKey\n";
	exec("$phpCLIexec getTile.php -x $tileX -y $tileY --options='$options' > /dev/null 2>&1 &");	// не ждать
};
// Штатный алгоритм работает с двух концов, поэтому сразу получим первый и последний тайлы.
// Остальные будут загружены когда потребуются.
$fromTile = $tiles[0];
$toTile = end($tiles);
if($fromTile == $toTile){
	$res = getTile($fromTile);
	if(!$res){	// Ну мало ли... Конечно, проблема наличия первого и последнего тайлов к этому моменту уже решена.
		error_log("findRoute.php: couldn't get the pseudo DEM file $fromTile");
		exit(7);
	};
}
else {
	$res = getTile($fromTile);
	if(!$res){	// Ну мало ли... Конечно, проблема наличия первого и последнего тайлов к этому моменту уже решена.
		error_log("findRoute.php: couldn't get the pseudo DEM file $fromTile");
		exit(7);
	};
	$res = getTile($toTile);
	if(!$res){	// Ну мало ли... Конечно, проблема наличия первого и последнего тайлов к этому моменту уже решена.
		error_log("findRoute.php: couldn't get the pseudo DEM file $toTile");
		exit(7);
	};
};
//error_log("[findRoute] DEMzoom=$DEMzoom; DEMtileSize=$DEMtileSize;");
// Лучше, наверно, ограничить район поиска пути. Лучше путь не найден, чем вечный его поиск.
// Но всё же больше, чем расстояние, чтобы оно таки могло искать назад.
$maxSearchRadius = 1.5 * distanceToPoint($fromInGlobalPixels['x'].':'.$fromInGlobalPixels['y'],$toInGlobalPixels['x'].':'.$toInGlobalPixels['y']);

$startTime = hrtime(true);
list($success,$path) = realFindRoute($fromInGlobalPixels,$toInGlobalPixels,$maxSearchRadius);
//$path = smoothing(array_reverse($path),$scores);	// Повторное сглаживание способно убрать лишние загогулины
//$path = smoothing($path,$scores);
$endTime = hrtime(true);

$path = array_map(function ($poinInGlobalPixels){	// перекатаем из пиксельных в географические координаты
	global $DEMzoom,$DEMtileSize;
	return globalPixelsToGeo($poinInGlobalPixels,$DEMzoom,$DEMtileSize);
},$path);

//error_log("findRoute.php Допустимость проверена $safeCount раз, из них реально - $realSafeCount раз.");
//error_log("findRoute.php Видимость проверена $sightCount раз, из них реально $realSightCount раз.");
error_log("findRoute.php For time ".(($endTime-$startTime)/1000000000)." sec.");
error_log("findRoute.php Consume ".(memory_get_peak_usage(true)/1024)." Kb of memory");

ob_end_clean();
//header('Content-Type: application/xml;charset=utf-8;');
if($success){
	echo json_encode($path,JSON_UNESCAPED_UNICODE);
	exit(0);
}
else{
	error_log("findRoute.php: route from {$clioptions['from']} to {$clioptions['to']} not found");
	exit(10);
};

?>
