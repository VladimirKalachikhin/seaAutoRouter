<?php
/* Получает один тайл DEM и соответствующее количество тайлов S-57 (какого-то формата)
и создаёт один тайл псевдо-DEM с маской глубины, препятствиями и предпочтительными маршрутами

Return codes:
0
1	unknown error
2	bad tile number
5	Couldn't get the DEM tile
6	Couldn't get the S-57 tile
20	already loading

Порядок рисования объектов, видимо, должен быть в порядке возрастания непроходимости. Тогда
мель по DEM следует рисовать последней. Но в этом случае судовые ходы в узостях и каналы в мелях
будут зарисованы по DEM, что убивает весь смысл использовать S-57.
Если же сперва рисовать DEM, а потом всё остальное - может быть затирание границы глубины по DEM
какими-то полигонами, которые не по признаку глубины (например, "район ограниченного плавания").
Т.е., надо рисовать в порядке:

Какие-то районы и линии
Глубина по DEM
Абсолютно проходимые районы и линии
Абсолютные препятствия

Тогда каналы в мелях сохранятся, но если на канале есть мост недопустимого вертикального 
габарита - он будет препятствием.
*/
$clioptions = getopt("x:y:",array('options:'));
//echo "clioptions: "; var_dump($clioptions); echo "\n";
if(!$clioptions) {
	echo "
Getting a one DEM and S-57 tiles 
Usage:
php getTile.php  -x(int)tile_X -y(int)tile_Y [--options=string]

options - string with configuration file name, or json string of parameters as {\"key\":\"value\"}
The configuration file must be a json valid file.
"
	;
	exit(32);
};
if((!isset($clioptions['x'])) or (!isset($clioptions['y']))){
	error_log("getTile.php - no tile number");
	exit(2);
};
//
require('fIRun.php'); 	// 
if(IRun()){
	error_log("getTile.php - The tile {$verticalClearance}_{$shallowDepth}/{$DEMzoom}/{$DEMtileX}/{$DEMtileY} is already loaded.");
	exit(20);
};
//
$DEMtileX = (int)$clioptions['x']; $DEMtileY = (int)$clioptions['y'];
$DEMtile = array('x'=>$DEMtileX,'y'=>$DEMtileY);

require "fGeodesy.php";
require 'fCommon.php'; 	// 
require 'params.php'; 	// Пользовательские умолчальные значения. Считаем, что там есть строго всёю
extract($defaultOptions);	// 
if(!@$systemOptions['findRouteAlgorithm']) $systemOptions['findRouteAlgorithm'] = 'realFindRoute.php';
if(!@$systemOptions['phpCLIexec']) $systemOptions['phpCLIexec'] = trim(explode(' ',trim(shell_exec("ps -p ".(getmypid())." -o command=")))[0]);	// из PID системной командой получаем командную строку и берём первый отделённый пробелом элемент. Считаем, что он - команда запуска php. Должно работать и в busybox.
extract($systemOptions);	// 

if(isset($clioptions['options'])){
	$options = json_decode($clioptions['options'],true);
	if($options === null){
		if(file_exists($clioptions['options'])){
			$options = json_decode(file_get_contents($clioptions['options']),true);
		};
	};
	//echo "options: "; print_r($options); echo "\n"; exit;
	extract($options,EXTR_IF_EXISTS | EXTR_OVERWRITE);	// переписываем умолчалные указанными. Считаем, что в params.php полный список переменных, иначе нельзя будет указать то, чего нет в params.php. Может, это и правильно...
};
$DEMtilesSource = html_entity_decode($DEMtilesSource);
$S57tilesSource = html_entity_decode($S57tilesSource);
// Организуем своё имя кеша псевдоDEM тайлов для каждого конфига, включая полученный от юзера,
// для чего сперва соберём текущий конфиг обратно в массив, а потом получим его хеш.
$optHash = array();
foreach($defaultOptions as $key=>$value){
	$optHash[$key] = $$key;	// т.е., = значению переменной, имя которой в $key
};
//echo "\nТайл псевдо-DEM будет создан с параметрами: "; print_r($optHash); echo "\n";
$optHash = hash('crc32b',serialize($optHash));

$outputIMGfile = "{$tileCacheDir}/{$optHash}/{$DEMzoom}/{$DEMtileX}";
if(!file_exists($outputIMGfile)) mkdir($outputIMGfile, 0777, true);
$outputIMGfile .= "/{$DEMtileY}.png";
//echo "и сохранён с именем $outputIMGfile\n\n";

// Классы / слои S-57 (и левые из skippo и др.) и стоимость прохождения точки этого класса, 0-255
// 255 - абсолютное препятствие, берег, скала
// 0 - нет препятствий: судовой ход, канал
// 127 - обычная акватория вне судового хода, норма
// >127 - благоприятная акватория, <127 - неблагоприятная акватория
// Рисование объектов происходит в порядке этого массива.
$S57classes = array(
	'commonness'=>array(	// чистая вода 127
		'UNSARE'=>159,	// необследованный район
		'PRCARE'=>159,	// Район повышенной осторожности плавания
		//'PRCARE_LINE'=>159,	// skippo
		'ACHBRT'=>159,	// Якорное место
		'ACHBRT_LINE'=>159,	// skippo
		'ACHARE'=>159,	// Якорная стоянка
		'ACHARE_LINE'=>159,	// skippo
		//'RESARE'=>191,	// район ограниченного плавания С пустым списком RESTRN вообще рисовать не будем.
		'RESARE_27'=>159,	// район ограниченного плавания Скорость ограничена
		'RESARE_13'=>159,	// район ограниченного плавания Тихий ход (не создавать волну)
		'RESARE_14'=>191,	// район ограниченного плавания Район, который следует избегать
		'RESARE_8'=>191,	// район ограниченного плавания Вход ограничен
		//'RESARE_LINE'=>191,	// skippo
		'MIPARE'=>191,	// район боевой подготовки
		//'MIPARE_LINE'=>191,	// skippo
	),
	'DEMobstacles'=>array(),
	'favorables'=>array(	// благоприятно для движения
		'RECTRC'=>0,	// рекомендованный курс
		'RCRTCL'=>0,	// центр рекомендованного пути
		'TSSLPT'=>0,	// Часть полосы системы разделения движения
		'DWRTPT'=>0,	// участок глубоководного пути
		//'DWRTPT_LINE'=>0,	// skippo
		'CANALS'=>0,	// канал
		//'waterway'=>0,	// судовой ход openwaters.seamap
		//'seamark'=>0,	// openwaters.seamap там есть ferry_route. Казлы. Оказалось - эти казды - OSM. У них так реально принято.
		'DWRTCL'=>63,	// осевая линия глубоководного пути
	),
	'obstacles'=>array(	// препятствия
		'WEDKLP'=>223,	// водоросли
		'MARCUL'=>223,	// морская ферма
		'MARCUL_LINE'=>223,	// морская ферма skippo
		'FSHFAC'=>255,	// рыболовные сооружения
		'FSHFAC_LINE'=>255,	// рыболовные сооружения skippo
		'OBSTRN'=>255,	// опасности
		'WRECKS'=>255,	// затонувшие суда
		'UWTROC'=>255,	// подводная осыхающая скала
		'BOYISD'=>255,	// Буй отдельной опасности
		'BRIDGE'=>255,	// мост
		'CBLOHD'=>255,	// ЛЭП
		'DAMCON'=>255,	// плотина
		'DYKCON'=>255,	// дамба
		'VEGATN'=>255,	// древесная растительность, не только на воде
		'PYLONS'=>255,	// Пилон (опора моста)
		'PILPNT'=>255,	// свая
		'LNDMRK'=>255,	// вообще - ориентир, но это и труба фабрики, и ветроэлектростанция на воде
		'SOUNDG'=>255,	// отметка глубины
		'DEPCNT'=>255,	// изобата
		'RESARE_7'=>255,	// район ограниченного плавания Вход запрещен
	),
);
$RESTRNs = array(7,14,8,13,27);	// атрибуты RESTRN класса (слоя) RESARE, которые будем воспринимать, в порядке убывания значимости

// Получение тайла DEM
$url = str_replace(array('{z}','{x}','{y}'),array($DEMzoom,$DEMtileX,$DEMtileY),$DEMtilesSource);	
//echo "getTile.php Тайл DEM: DEMzoom=$DEMzoom; tileX=$DEMtileX; tileY=$DEMtileY;\n";
//echo "getTile.php [] url=$url;\n";
$img = file_get_contents($url,false); 	// 
if(!$img){
	error_log("getTile.php Couldn't get the DEM tile $url");
	exit(5);
};
//echo "getTile.php Получено DEM ".mb_strlen($img,'8bit')." байт\n";
$sourceDEMimg = imagecreatefromstring($img);
$width = imagesx($sourceDEMimg);
$height = imagesy($sourceDEMimg);

// Создаём псевдо-DEM картинку
$DEMimg = imagecreatetruecolor($width, $height);
// Выделение памяти под цвета заливки
// Будем в градациях зелёного.
$obstacleColor = imagecolorallocate($DEMimg,0,255,0);	// абсолютное препятствие
$clearColor = imagecolorallocate($DEMimg,0,127,0);	// нормальная вода
imagefilledrectangle($DEMimg, 0, 0, $width, $height, $clearColor);	// закрасим весь наш псевдо-DEM в цвет нормальной воды.

//$startTime = hrtime(true);
// Получение тайла S-57
if(@$S57tilesSource){
	$tiles = tileNum2tileNum($DEMzoom,$DEMtileX,$DEMtileY,$S57zoom);
	$geometries = array();
	foreach($tiles as $tile){
		extract($tile);
		$tileFile = tmpfile();
		$tileName = stream_get_meta_data($tileFile)['uri'];
		$url = str_replace(array('{z}','{x}','{y}'),array($z,$x,$y),$S57tilesSource);	
		//echo "[getTile] Получение тайла S-57: url=$url;\n";
		$opts = array(
			'http'=>array(
				//'method'=>"GET",
				//'header'=>"User-Agent: $userAgent\r\n" . "$RequestHead\r\n",
				//'proxy'=>'tcp://127.0.0.1:8118',
				'timeout' => 60,
				'request_fulluri'=>TRUE
			)
		);
		$context = stream_context_create($opts);
		$res = copy($url,$tileName,$context);
		if($res === false){
			error_log("getTile.php Couldn't get the S-57 vmt tile $url");
			exit(6);
		};
		//echo "Получен тайл S-57: $z/$x/$y;\n";
		// Тайл получен, извлекаем информацию
		
		$output = array();
		//$ret = exec("ogrinfo -json -if MVT -so $tileName",$output,$result_code);
		$ret = exec("ogrinfo -json -if MVT $tileName",$output,$result_code);	// чёта без разницы... -so должно Summary Only: suppress listing of individual features and show only summary information like projection, schema, feature count and extents.
		//echo "[getTile] Получено MVT ".mb_strlen(implode("\n",$output),'8bit')." байт\n"; exit;
		$geoJSON = json_decode(implode("\n",$output),true);
		//echo "[getTile] geoJSON:"; print_r($geoJSON); echo "\n\n";	//exit;
		$res = array();	// Все слои (классы) в этом тайле
		foreach($geoJSON['layers'] as $layer){
			$res[$layer['name']] = 1;	// Потому что isset быстрей, чем in_array
		};
		$tileLayers = array();	// слои (объекты), из тех, которые нам нужны, и которые есть только в этом тайле
		foreach($S57classes as $order => $classes){
			if($order == 'DEMobstacles') continue;
			foreach($classes as $className => $v){
				if(!isset($res[$className])) continue;	// вообще-то, это пересечение массивов, но говорят, что так быстрее.
				$tileLayers[] = $className;
			};
		};
		unset($res);
		foreach($tileLayers as $className){	// здесь только те наименования слоёв, которые реально встречались
			unset($output);
			// Чтобы координаты в градусах. В относительных единицах что-то не получается...
			$ret = exec("ogr2ogr -if MVT -s_srs EPSG:3857 -t_srs EPSG:4326 -oo Z=$z -oo X=$x -oo Y=$y -f GeoJSON /vsistdout/ $tileName $className 2>/dev/null",$output,$result_code);
			//echo "getTile.php className=className; result_code=$result_code;\n";
			$geoJSON = json_decode(implode("\n",$output),true);
			//echo "[getTile] S-57 Z=$z; X=$x; Y=$y; geoJSON:"; print_r($geoJSON); echo "\n\n";	exit;
			foreach($geoJSON['features'] as $feature){
				//echo "[getTile] feature:"; print_r($feature); echo "\n";
				switch($className){
				// Учёт особых свойств класса. Ага, такой костыль. Нуачё?
				case 'SOUNDG':	// отметка глубины
					if($feature['properties']['ZVALUE'] > $shallowDepth){	// 
						continue 2;	// если глубина больше минимальной - это не запрещённая точка
					};
					break;
				case 'DEPCNT':	// отметка глубины
					if($feature['properties']['VALDCO'] > $shallowDepth){	// 
						continue 2;	// если глубина больше минимальной - это не запрещённая точка
					};
					break;
				case 'WRECKS':	// затонувшее судно
					if(isset($feature['properties']['VALSOU']) and $feature['properties']['VALSOU'] > $shallowDepth){	// isset вместо @, говорят, что так быстрее. Javascript какой-то...
						continue 2;	// если глубина над затонувшим судном указана, и она больше минимальной - это не запрещённая точка
					};
					break;
				case 'OBSTRN':	// затонувшее судно
					if(isset($feature['properties']['VALSOU']) and $feature['properties']['VALSOU'] > $shallowDepth){	// isset вместо @, говорят, что так быстрее. Javascript какой-то...
						continue 2;	// если глубина опасности указана, и она больше минимальной - это не запрещённая точка
					};
					break;
				case 'RECTRC':	// рекомендованный курс
					if(isset($feature['properties']['DRVAL1']) and $feature['properties']['DRVAL1'] < $shallowDepth){
						continue 2;	// если глубина судового хода указана, и она меньше минимальной - это не благоприятная акватория
					};
					break;
				case 'BRIDGE':	// мост
					//echo "[getTile] S-57 BRIDGE Z=$z; X=$x; Y=$y; geoJSON:"; print_r($geoJSON); echo "\n\n";
					if(isset($feature['properties']['VERCLR']) and $feature['properties']['VERCLR'] >= $verticalClearance){
						continue 2;	// если высота указана, и она больше высоты судна - это нормальная акватория
					};
					break;
				case 'CBLOHD':	// ЛЭП
					//echo "[getTile] S-57 Z=$z; X=$x; Y=$y; geoJSON:"; print_r($geoJSON); echo "\n\n";	exit;
					if(isset($feature['properties']['VERCSA']) and $feature['properties']['VERCSA'] >= $verticalClearance){
						continue 2;	// если высота указана, и она больше высоты судна - это нормальная акватория
					};
					break;
				case 'RESARE':	// район ограниченного плавания
					//echo "[getTile] S-57 Z=$z; X=$x; Y=$y; feature:"; print_r($feature); echo "\n\n";	exit;
					foreach($RESTRNs as $RESTRN){
						if(in_array($RESTRN,$feature['properties']['RESTRN'])){	// RESTRN всегда есть?
							$className = "RESARE_$RESTRN";
							break;	// поскольку в $RESTRNs они по убыванию значимости - рисовать будем первое совпадение
						};
					};
					break;
				/*/
				case 'waterway':	// openwaters.seamap
					//echo "[getTile] waterway feature:"; print_r($feature); echo "\n";
					if(($feature['properties']['category']!='canal')and($feature['properties']['category']!='fairway')){	// stream, drain
						continue 2;
					};
					break;
				case 'seamark':	// openwaters.seamap
					if(($feature['properties']['type']!='ferry_route')and($feature['properties']['type']!='recommended_track')){	// stream, drain
						continue 2;
					};
					break;
				/*/
				};
				// Собираем
				$geometries[$className][] = $feature['geometry'];
			};
		};
	};
};
//echo "geometries: "; print_r($geometries); echo "\n"; exit;
//echo "\nРисуем \n";
// В $geometries порядок разделов произвольный из-за того, что он заполняется из нескольких
// тайлов, в каждом из которых не всё есть.
// Поэтому в $geometries вообще нет разделов, а здесь цикл по основному массиву,
// что гарантирует правильный порядок разделов.
foreach($S57classes as $order=>$classes){
	//echo "\t$order \n";
	if($order == 'DEMobstacles') {
		// Нарисуем непроходимую глубину по DEM
		drivingDEMpoints($sourceDEMimg,-$shallowDepth,$DEMimg,$obstacleColor);
		continue;
	};
	foreach($classes as $className=>$colorVal){
		if(!isset($geometries[$className])) continue;
		//echo "\t\t$className \n";
		$color = imagecolorallocate($DEMimg,0,$colorVal,0);	// Создание цветов для обстановки
		foreach($geometries[$className] as $geometry){
			//echo "geometry: "; print_r($geometry); echo "\n";
			drivingGeometries($geometry,$color);
		};
	};
};
//$endTime = hrtime(true);
//echo "За время ".(($endTime-$startTime)/1000000000)." сек.\n\n";

// Сохранение результата. Используем сжатие 9 (максимальное) без фильтра для чистоты маски.
imagepng($DEMimg, $outputIMGfile, 9, PNG_NO_FILTER);
// Освобождение памяти
imagedestroy($DEMimg);

exit(0);




function drivingDEMpoints($srcImage,$threshold,&$DEMimg,$color){
/**/
$width = imagesx($srcImage);
$height = imagesy($srcImage);

// Основной цикл обхода пикселей
for ($y = 0; $y < $height; $y++) {
	for ($x = 0; $x < $width; $x++) {
		$rgb = imagecolorat($srcImage, $x, $y);
		// Распаковка ARGB. В web-кодировке alpha-канал может отсутствовать или быть фиксированным.
		$a = ($rgb >> 24) & 0xFF;
		$r = ($rgb >> 16) & 0xFF;
		$g = ($rgb >> 8) & 0xFF;
		$b = $rgb & 0xFF;
		$elevation = ($r * 256 + $g + ($b / 256.0)) - 32768;	// высотa по формуле Terrarium
		// Заливка пикселя в зависимости от высоты
		if ($elevation > $threshold) imagesetpixel($DEMimg, $x, $y, $color);
	};
};
}; // end function drivingDEMpoints


function drivingGeometries($geometry,$color){
global $DEMtile,$DEMimg;
switch($geometry['type']){
case 'Point':
	drivePoint($geometry['coordinates'],$DEMtile,$DEMimg,$color);
	break;
case 'MultiPoint':
	foreach($geometry['coordinates'] as $point){
		drivePoint($point,$DEMtile,$DEMimg,$color);
	};
	break;
case 'LineString':
	for($i=0;$i<count($geometry['coordinates'])-1;$i++){
		driveLine($geometry['coordinates'][$i],$geometry['coordinates'][$i+1],$DEMtile,$DEMimg,$color);
	};
	break;
case 'MultiLineString':
	foreach($geometry['coordinates'] as $line){
		for($i=0;$i<count($line)-1;$i++){
			driveLine($line[$i],$line[$i+1],$DEMtile,$DEMimg,$color);
		};
	};
	break;
case 'Polygon':
	drivePolygon($geometry['coordinates'],$DEMtile,$DEMimg,$color);
	break;
case 'MultiPolygon':
	foreach($geometry['coordinates'] as $polygon){
		drivePolygon($polygon,$DEMtile,$DEMimg,$color);
	};
	break;
case 'GeometryCollection':
	foreach($geometry['geometries'] as $geom){
		drivingGeometries($geom,$color);
	};
	break;
default:
	echo "[drivingGeometries] geometry:"; print_r($geometry); echo "\n\n";	exit;
};
}; // end function drivingGeometries


function drivePoint($point,$DEMtile,&$DEMimg,$color){
/*
$point - GeoJSON point
$DEMtile = array('x'=>int,'y'=>int)
*/
global $DEMzoom,$DEMtileSize;

$point = array_combine(array('lon','lat'),$point);	// в географических координатах
$point = geoToGlobalPixels($point,$DEMzoom,$DEMtileSize);	// в пиксельных координатах
//echo "[drivePoint] Pix Координаты: "; print_r($point); echo "\n";
// Теперь - определим координаты внутри DEM тайла. Если они за пределами тайла - ну, оно не нарисуется...
$GDpoint = globalPixelsTOtileLocal($point,$DEMtile,$DEMtileSize);
//echo "Нанести на DEM тайл номер "; print_r($tile); echo "\n";
imagesetpixel($DEMimg, $GDpoint['x'], $GDpoint['y'], $color);
}; // end function drivePoint


function driveLine($pointFrom,$pointTo,$DEMtile,&$DEMimg,$color){
/*
$pointFrom,$pointTo - GeoJSON point
$DEMtile = array('x'=>int,'y'=>int)
*/
global $DEMzoom,$DEMtileSize;

$pointFrom = array_combine(array('lon','lat'),$pointFrom);	// в географических координатах
$pointFrom = geoToGlobalPixels($pointFrom,$DEMzoom,$DEMtileSize);	// в пиксельных координатах
$pointTo = array_combine(array('lon','lat'),$pointTo);	// в географических координатах
$pointTo = geoToGlobalPixels($pointTo,$DEMzoom,$DEMtileSize);	// в пиксельных координатах
// Теперь - определим координаты концов линии внутри DEM тайла.
// Если координаты за пределами тайла - линия всё равно нарисуется.
$GDpointFrom = globalPixelsTOtileLocal($pointFrom,$DEMtile,$DEMtileSize);
$GDpointTo = globalPixelsTOtileLocal($pointTo,$DEMtile,$DEMtileSize);
//echo "[driveLine] line segment:"; print_r($GDpointFrom); print_r($GDpointTo); echo "\n";
//imageline($DEMimg,$GDpointFrom['x'],$GDpointFrom['y'],$GDpointTo['x'],$GDpointTo['y'],$color);
imagelineDDA($DEMimg,$GDpointFrom['x'],$GDpointFrom['y'],$GDpointTo['x'],$GDpointTo['y'],$color);
}; // end function driveLine


function drivePolygon($Polygon,$DEMtile,&$DEMimg,$color){
/*
$Polygon - GeoJSON Polygon
$DEMtile = array('x'=>int,'y'=>int)
*/
global $DEMzoom,$DEMtileSize;

//echo "[drivePolygon] Polygon: "; print_r($Polygon); echo "\n"; exit;
$GDpolygon = array();
// В данном случае мы берём только $Polygon[0], потому что спецификация https://datatracker.ietf.org/doc/html/rfc7946#section-3.1.1
// говорит, что первое "кольцо" полигона обязано быть внешним. Верим, что ogr соблюдает спецификацию.
foreach($Polygon[0] as $point){
	$point = array_combine(array('lon','lat'),$point);	// в географических координатах
	$point = geoToGlobalPixels($point,$DEMzoom,$DEMtileSize);	// в пиксельных координатах
	$GDpoint = globalPixelsTOtileLocal($point,$DEMtile,$DEMtileSize);	// в локальных координатах тайла DEM
	$GDpolygon[] = $GDpoint['x'];
	$GDpolygon[] = $GDpoint['y'];
};
//echo "[drivePolygon] GDpolygon: "; print_r($GDpolygon); echo "\n"; exit;
imagefilledpolygon($DEMimg, $GDpolygon, $color);
}; // end function drivePolygon


function imagelineDDA(&$img,$x1,$y1,$x2,$y2,$color){
/* алгоритм 2D DDA (Digital Differential Analyzer) в целых числах

Всегда рисует ступенчатую линию, никогда по диагонали. Просто не вычисляет эту ситуацию
всегда заполняя один из углов диагонали.
*/
// Разница координат
$dx = $x2 - $x1;
$dy = $y2 - $y1;

// Текущая позиция на сетке
$x = $x1;
$y = $y1;

// Рисуем стартовую точку
imagesetpixel($img,$x,$y,$color);

// Если точки совпадают - всё.
if($dx == 0 and $dy == 0) return true;
        
// Определяем направление движения (1, -1 или 0)
if($dx > 0) $step_x = 1;
elseif($dx < 0)$step_x = -1;
else $step_x = 0;
if($dy > 0) $step_y = 1;
elseif($dy < 0)$step_y = -1;
else $step_y = 0;
    
// Модули разностей для расчета шагов
$abs_dx = abs($dx);
$abs_dy = abs($dy);
    
// Ошибка накопления (scaled error)
// Начинаем с центра пикселя, поэтому базовая ошибка равна разности
$err = $abs_dx - $abs_dy;
//if($x1>20 and $x1<25) echo "[imagelineDDA]: $x1,$y1; $x2,$y2; step_x=$step_x; step_y=$step_y;\n";
    
// Количество шагов равно сумме проекций (в худшем случае пройдем по L1-метрике)
// Но мы будем двигаться, пока не достигнем финальной точки
while($x != $x2 or $y != $y2){
	// Удваиваем ошибку для проверки шагов по каждой оси
	$err2 = 2 * $err;
	//echo "err=$err;\n";

	// Флаги, фиксирующие, куда алгоритм собирается сделать шаг
	$step_done_x = false;
	$step_done_y = false;

	// Тут может быть шаг по горизонтали И шаг по вертикали.
	// Т.е., для диагонального шага не проверяется, _точно_ ли он прошёл через углы диагональных ячеек.
	// Вместо этого в какой-нибудь угол добавляется закрашенная ячейка (пиксель).
	if($err2 > -$abs_dy){
		$err -= $abs_dy;
		$x += $step_x;
		$step_done_x = true;
	};
	if($err2 < $abs_dx){
		$err += $abs_dx;
		$y += $step_y;
		$step_done_y = true;
	};
	// Если алгоритм сделал диагональный шаг (одновременно изменились X и Y),
	// значит, линия пересекла угол или прошла через стык.
	// ДОПОЛНИТЕЛЬНО добавляем угловой пиксель.
	if($step_done_x and $step_done_y){
		// Проверяем, какой пиксель был ближе к идеальной линии
		// Если err > 0 после шага по X, значит горизонтальный шаг преобладал
		if(($err - $abs_dx + $abs_dy) > 0) imagesetpixel($img,$x,$y-$step_y,$color);
		else imagesetpixel($img,$x - $step_x,$y,$color);
	};
	// Рисуем основную точку текущего шага
	imagesetpixel($img,$x,$y,$color);
};
return true;
};

?>
