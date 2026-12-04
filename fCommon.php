<?php
/*
heuristic(array $a, array $b)
reconstructRoute($fromKey,$toKey)
lineOfSight($points,$aKey,$bKey)
isNodeSafe($currX,$currY) Функция проверки безопасности узла
isNodeSafeGeo($pointGeo)
getNodeCost($point)
smoothing($path,&$scores)
superSmoothing($path,&$scores)

distanceToPoint($aKey, $bKey)
getTile($tileNum)

simplexmlxml2jsonArray($xml,$firstAttributes=array())
json2XMLstring($json,$root='xml')

extractFirstJson(string $string, bool $assoc = true)

*/


function heuristic(array $a, array $b): float {
/* Функция эвристики
Оценивает оставшуюся стоимость пути до цели
*/
global $tilesCache,$DEMtileSize;
/*/
list($tile,$GDpoint) = globalPixelsTOtileNum($a,$DEMtileSize);
$tileNum = $tile['x'].':'.$tile['y'];
$pointKey = $a['x'].':'.$a['y'];
$penalty = $tilesCache[$tileNum]['pointCosts'][$point];
/*/
$aKey = $a['x'].':'.$a['y'];
$bKey = $b['x'].':'.$b['y'];
$penalty = getNodeCost($aKey);
//echo "[heuristic] penalty=$penalty;\n";
$distance = distanceToPoint($aKey,$bKey);	// просто геометрическое расстояние
return $distance+$penalty;
//return $distance;
}; // end function Heuristic


function reconstructRoute($points,$key): array {
/* Восстановление пути из цепочки предков 
$key - _последний_ элемент цепочки.
Возвращается массив точек в порядке от _первого_ к $key.
*/
sscanf($key, "%d:%d", $x, $y);
$current = array('x'=>$x, 'y'=>$y);
$totalPath = array($current);
while (isset($points[$key]['parent'])) {
	$parentKey = $points[$key]['parent'];
	if($key == $parentKey) break;	// начальная точка помечена предком - собой?
	sscanf($parentKey, "%d:%d", $x, $y);
	$current = array('x'=>$x, 'y'=>$y);
	array_unshift($totalPath, $current);
	$key = $parentKey;
};
return $totalPath;
}; // end function reconstructRoute


function lineOfSight($aKey,$bKey,&$scores): bool {
/* Проверка видимости по прямой (line of sight) между двумя узлами. В координатах глобальных пикселей.
Используем целочисленный алгоритм Брезенхема для прямой.
Только, б..., алгоритм Брезенхама тут недопустим, поскольку может пропускать пиксели, затронутые 
прямой, поэтому алгоритм дополнен примочкой, гарантирующей покрытие всех пикселей. 
Оно так и называется: алгоритм суперпокрытия, и, почему-то, DDA (Digital Differential Analyzer).
Или я что-то не понял...

Но на самом деле, это "суперпркрытие" не нужно, если осуществляется проверка допустимости точки.
Затронутые прямой пикселы проверяются там.
А иначе, если и то и то - проверка допустимости уходит дальше проверки, например, окрестности, 
и допустимая точка окрестности оказывается недопустимой при проверке видимости.
Т.е., фактически, алгоритм DDA порождает артефакты, вызывающие срабатывание проверки допустимости 
там, где она уже была адекватно проведена.

Факт видимости кешируется в $DEMsights
*/
global $safeCount;
global $realSightCount;

global $DEMsights;
$abKey = "{$aKey}-{$bKey}";
if(isset($DEMsights[$abKey])) return $DEMsights[$abKey];
$realSightCount ++;

sscanf($aKey, "%d:%d", $x0, $y0);
sscanf($bKey, "%d:%d", $x1, $y1);

$dx = abs($x1 - $x0);
$dy = abs($y1 - $y0);
$sx = $x0 < $x1 ? 1 : -1;
$sy = $y0 < $y1 ? 1 : -1;
$err = $dx - $dy;

// Флаги, фиксирующие, куда алгоритм собирается сделать шаг
$step_done_x = false; $step_done_y = false;
$currentKey = "{$x0}:{$y0}";
while (true) {
	// Собственно проверка видимости
/*//// FOR TEST /////
if($aKey=='1155166:616115' and $bKey=='1155167:616114'){
	echo "[lineOfSight] currentKey=$currentKey; \n";
	//exit;
};
/*//// FOR TEST /////
	$safeCount ++;
	if(!isset($scores[$currentKey]['nodeSafe'])) $scores[$currentKey]['nodeSafe'] = isNodeSafe($x0, $y0);	//
	$nodeSafe = $scores[$currentKey]['nodeSafe'];
	if (!$nodeSafe) {	// запрещённая точка, видимости нет
		$DEMsights[$abKey] = false;	// кешируем результат
		return false;
	};
	/*/
	if($step_done_x and $step_done_y){	// у нас только что был проверен боковой пиксель, теперь надо проверить основной.
		$step_done_x = false; $step_done_y = false;
		$currentKey = "{$x0}:{$y0}";
		continue;
	};
	/*/
	if (($x0 == $x1) and ($y0 == $y1)) break;	// всё, достигли второй точки - видимость есть

	$e2 = 2 * $err;
	if ($e2 > -$dy) {
		$err -= $dy;
		$x0 += $sx;
		$step_done_x = true;
	};
	if ($e2 < $dx) {
		$err += $dx;
		$y0 += $sy;
		$step_done_y = true;
	};
	/*/ Если алгоритм сделал диагональный шаг (одновременно изменились X и Y),
	// значит, линия пересекла угол или прошла через стык.
	// В обычном Брезенхеме мы бы просто пошли по диагонали.
	// В суперпокрытии мы ДОПОЛНИТЕЛЬНО проверяем боковой пиксель.
	// Т.е., в этом случае у нас есть на проверку не один пиксель, а сразу два.
	if($step_done_x and $step_done_y){
		//echo "[lineOfSight] Вбок \n";
		// Проверяем, какой пиксель был ближе к идеальной линии
		// Если err > 0 после шага по X, значит горизонтальный шаг преобладал
		if(($err - $dx + $dy) > 0) $currentKey = "$x0:".($y0-$sy);
		else $currentKey = ($x0-$sx).":$y0";
	}
	else $currentKey = "{$x0}:{$y0}";
	/*/
	$currentKey = "{$x0}:{$y0}";
};
$DEMsights[$abKey] = true;
return $DEMsights[$abKey];
}; // end function lineOfSight


function isNodeSafe($currX,$currY){
/* Функция проверки безопасности узла
Узел считается безопасным, если он находится дальше safetyRadiusPIX от всех запрещенных точек

На самом деле, нам нужно узнать, есть ли в квадрате 2 * safetyRadiusPIX вокруг текущей точки
хоть одна запрещённая точка.
Но проверка затратна, а положение каждой текущей точки отличается от предыдущей на шаг.
Т.е., большинство уже проверенных точек окрестности должны быть проверены повторно.
Поэтому можно хранить уже проверенные точки, причём глобально, ибо собственно сведения о мели
не зависят от строящегося маршрута. Когда как точки, запрещённые из-за близости к мели - таки
зависят. Поэтому глобально хранятся именно сами точки мели.
*/
global $shallowDepth,$safetyRadiusPIX,$DEMtileSize,$DEMzoom,$S57zoom,$tilesCache;
global $realSafeCount;
$realSafeCount ++;
//error_log("[isNodeSafe] $currX:$currY; safetyRadiusPIX=$safetyRadiusPIX;");
//echo "[isNodeSafe] в точке "; print_r(globalPixelsToGeo(array('x'=>$currX,'y'=>$currY),$DEMzoom,$DEMtileSize)); echo "\n";
// Определим, какое расстояние до препятствия будем применять для этой точки
$realSafetyRadiusPIX = $safetyRadiusPIX;
$penalty = getNodeCost($currX.':'.$currY);
//echo "[isNodeSafe] penalty=$penalty;\n";
if($penalty>254) return false;
// Т.е., для "обычной" точки, где стоимость прохождения == 128, расстояние до
// препятствия будет указанное в конфигурации. А для канала, где стоимость 0 - и расстояние будет 0.
// Таким образом станет возможным прокладка маршрута под мостами и по каналам.
$realSafetyRadiusPIX = (int)floor($realSafetyRadiusPIX * $penalty / 128);	
//echo "[isNodeSafe] realSafetyRadiusPIX=$realSafetyRadiusPIX;\n";
// Получим список координат, требующих проверки
$needForbiddenPointsKEYS = array();
//echo "[isNodeSafe] ".(($currX-$realSafetyRadiusPIX)-($currX+$realSafetyRadiusPIX))."\n";
for($x=$currX-$realSafetyRadiusPIX;$x<$currX+$realSafetyRadiusPIX;$x++){
	for($y=$currY-$realSafetyRadiusPIX;$y<$currY+$realSafetyRadiusPIX;$y++){
		if(($x==$currX) and ($y==$currY)) continue;	// Себя проверили раньше.
		$needForbiddenPointsKEYS[] = "{$x}:{$y}";
	};
};
//echo "[isNodeSafe] needForbiddenPointsKEYS: "; print_r($needForbiddenPointsKEYS); echo "\n"; exit;
foreach($needForbiddenPointsKEYS as $point){
	if(getNodeCost($point)>254) return false;	// это быстрее, чем кешировать глубину
};
return true;
}; // end function isNodeSafe


function isNodeSafeGeo($pointGeo){
global $DEMtileSize,$DEMzoom;
//echo "[isNodeSafeGeo] DEMzoom=$DEMzoom; DEMtileSize=$DEMtileSize;\n";
//echo "[isNodeSafeGeo] pointGeo: "; print_r($pointGeo); echo "\n";
$pointInGlobalPixels = geoToGlobalPixels($pointGeo,$DEMzoom,$DEMtileSize);	// fGeodesy.php
//echo "[isNodeSafeGeo] pointInGlobalPixels: "; print_r($pointInGlobalPixels); echo "\n";
return isNodeSafe($pointInGlobalPixels['x'],$pointInGlobalPixels['y']);
}; // end function isNodeSafeGeo


function getNodeCost($point){
global $DEMtileSize,$tilesCache;
sscanf($point, "%d:%d", $pointX, $pointY);	// эта штука радикально быстрей explode
list($tile,$GDpoint) = globalPixelsTOtileNum(array('x'=>$pointX,'y'=>$pointY),$DEMtileSize);
$tileNum = $tile['x'].':'.$tile['y'];
//echo "[getNodeCost] tileNum=$tileNum;\n";
// Однако, такого тайла может не быть в $tilesCache, так что надо синхронно получить. Может быть, из интернета.
// тайла нет, получить.
// Если там проблемы с получением - оно обломится совсем ещё там, поэтому здесь не надо
// проверять наличие картинки. 
// А оно может и не обломиться, и получить картинку частично. Тогда она будет false.
if(empty($tilesCache[$tileNum]['img'])) {
	//error_log("[getNodeCost] Нужен тайл $tileNum, но его не запасли. Получаем.");
	$res = getTile($tileNum);	// ждать
	// если там не удалось получить или создать псевдо-DEM тайл - эта точка непроходима.
	// Возможно, для следующей точки всё получится, и тогда маршрут создастся, хоть и странный.
	if($res === false) return INF;	
};
// Получаем цвет пикселя
$colorIndex = imagecolorat($tilesCache[$tileNum]['img'],$GDpoint['x'],$GDpoint['y']);
$g = ($colorIndex >> 8) & 0xFF; // у нас же в градациях зелёного?
if($g == 255) $g = INF;	// на всякий случай, хотя 255 должно хватить
//echo "[getNodeCost] стоимость (цвет) g=$g;\n";
return $g;
}; // end function getNodeCost


function smoothing($path,&$scores){
/* 
Здесь всё равно - $path с начала или с конца 
*/
global $realSightCount,$sightCount;	// FOR TEST 
if(!$path) return $path;
if(count($path)<3) return $path;
$n = count($path);	// Нужно заранее, ибо оно меняется при unset
for($i=2;$i<$n;$i++){
	$currentKey = "{$path[$i]['x']}:{$path[$i]['y']}";
	if(isset($path[$i-2])) $grandParentKey = "{$path[$i-2]['x']}:{$path[$i-2]['y']}";
	//echo "[smoothing] grandParentKey=$grandParentKey;\n";
	$sightCount ++;
	if(lineOfSight($grandParentKey,$currentKey,$scores)){
		unset($path[$i-1]);
	}
	else{
		//echo "[smoothing] Нет видимости между grandParentKey=$grandParentKey; currentKey=$currentKey;\n";
	};
};
return array_values($path);	// перенумеровать
}; // end function smoothing


function superSmoothing($path,&$scores){
/* Оно портит результат поиска пути, т.е., последовательность предков в $scores!!! 
Поэтому, если криво сработает, то упс. 
$path - _должен_ быть с начала.
*/
global $realSightCount,$sightCount;	// FOR TEST 
if(!$path) return $path;
if(count($path)<3) return $path;
$n = count($path)-1;
for($i=$n;$i>=0;$i--){
	$currentKey = "{$path[$i]['x']}:{$path[$i]['y']}";
	//echo "[superSmoothing] i=$i; currentKey=$currentKey;\n";
	for($k=0;$k<$i;$k++){
		$grandParentKey = "{$path[$k]['x']}:{$path[$k]['y']}";
		//echo "\t[superSmoothing] k=$k; grandParentKey=$grandParentKey;\n";
		$sightCount ++;
		if(lineOfSight($grandParentKey,$currentKey,$scores)){
			//echo "\t[superSmoothing] grandParentKey=$grandParentKey; scores[$currentKey]['parent']={$scores[$currentKey]['parent']}\n";
			//echo "\t[superSmoothing] Видимость между grandParentKey и currentKey есть.\n";
			$scores[$currentKey]['parent'] = $grandParentKey;
			if($grandParentKey == $path[0]) break 2;	// достигли начала маршрута, дальше не надо проверять.
			//echo "i=$i; n=$n; k=$k;\n";
			//$i=$n-$k+1;	// проверять точки между i и k - какой смысл? Чёта я не понял...
			break;	// найден самый дальний видимый предок
		};
	};
};
$path = reconstructRoute($scores,"{$path[$n]['x']}:{$path[$n]['y']}");
//echo "[superSmoothing] path="; print_r($path); echo "\n";
return $path;
}; // end function superSmoothing





function distanceToPoint($aKey, $bKey){
/* Функция расстояния между точками, в декартовых координатах, на плоскости
Так как требуется евклидово расстояние, используется теорема Пифагора
*/
sscanf($aKey, "%d:%d", $x0, $y0);
sscanf($bKey, "%d:%d", $x1, $y1);
$dx = $x0 - $x1;
$dy = $y0 - $y1;
return sqrt($dx * $dx + $dy * $dy);
}; // end function distanceToPoint 


function getTile($tileNum){
/* Получает/создаёт псевдо-DEM картинку, но не возвращает её, а записывает в глобальный массив
$tileNum - строка x:y 
*/
global $tilesCache,$tileCacheDir,$DEMzoom,$S57zoom,$currentOptions,$phpCLIexec,$ttl;
sscanf($tileNum, "%d:%d", $tileX, $tileY);
$pseudoDEMfile = "{$tileCacheDir}/{$DEMzoom}/{$tileX}/{$tileY}.png";
clearstatcache(true,$pseudoDEMfile);
$options = json_encode($currentOptions,JSON_UNESCAPED_UNICODE);
$execSTR = "$phpCLIexec getTile.php -x $tileX -y $tileY --options='$options'  2>&1";	// ждать
clearstatcache(true,$pseudoDEMfile);
if(!$mtime=@filemtime($pseudoDEMfile)){
	//error_log("[getTile] Псевдо-DEM тайла $pseudoDEMfile нет, создаём.");
	for($i=0;$i<60;$i++){	// ну за 30-то секунд кто-то там скачает тайл? Авотхрен: .mbtiles от OpenDataCharts можно скачивать и минуту.
		//error_log("[getTile] Попытка $i. Запускаем создание псевдо-DEM файла");
		$ret = exec($execSTR,$output,$result_code);
		//error_log("[getTile] Попытка $i. Создание псевдо-DEM файла завершилось с кодом $result_code");
		switch($result_code){
		case 0:	// тайл создался успешно
			break 2;
		case 20:	// тайл уже создаётся
			sleep(1);
			clearstatcache(true,$pseudoDEMfile);
			if(file_exists($pseudoDEMfile)) break 2;
			break;
		default:	// что-то пошло не так
			error_log("[getTile] ERROR: The getTile.php couldn't get the pseudo DEM tile $pseudoDEMfile with code $result_code, this run as: $execSTR");
			return false;
		};
	};
	//error_log("... создали.");
}
else {	// Псевдо-DEM тайл есть.
	if((time()-$ttl)>$mtime){	// но он протух
		//error_log("[getTile] Псевдо-DEM тайл $pseudoDEMfile протух, запускаем создание нового.");
		$ret = exec($execSTR.' &',$output,$result_code);	// запустить создание нового, не ждать результата
	};
};
clearstatcache(true,$pseudoDEMfile);
$img = file_get_contents($pseudoDEMfile,false); 	// 
if(!$img){
	error_log("[getTile] ERROR: Couldn't create the pseudo DEM tile $pseudoDEMfile");
	exit(7);	// При невозможности создать - пусть всё обламывается
	//return false;
};
//echo "[getTile] Получено ".mb_strlen($img,'8bit')." байт\n";
$tilesCache[$tileNum]['img'] = imagecreatefromstring($img);
// Не будем проверять успешность импорта картинки, ибо там png, и должно.
//echo "[getTile] tilesCache[$tileNum]: "; print_r($tilesCache[$tileNum]); echo "\n"; exit();
return true;
}; // end function getTile


function simplexmlxml2jsonArray($xml,$firstAttributes=array()){
//$json = str_replace('{}','""',json_encode($xml,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
// simplexml пустое поле считает пустым объектом, json_encode делает его пустым объектом, а
// json_decode - пустым массивом. Упс. А это  - пустая строка.
$json = str_replace('{}','""',json_encode($xml,JSON_UNESCAPED_UNICODE));
//echo "[simplexmlxml2jsonArray] json string=$json;\n";
$json = json_decode($json,true);
foreach($firstAttributes as $key => $value){
	$json['@attributes'][$key] = $value;
};
//echo "[simplexmlxml2jsonArray] json: "; print_r($json); echo "\n"; exit;
return $json;
}; // end function simplexmlxml2jsonArray


function json2XMLstring($json,$root='xml'){
$nodeOpen = false;
$xmlString = '';
foreach($json as $key=>$value){
	// есть только два варианта - кодируем список одинаковых объектов или атирибуты одного
	//echo "[json2XMLstring] root=$root; key=$key;"; var_dump($value); echo "\n";
	if(is_int($key)){	// список одинаковых
		if(is_array($value)){
			//echo "Рекурсия, key=$key; root=$root; "; print_r($value); echo "\n";
			$xmlString .= json2XMLstring($value,$root,$xmlString);
		}
		else{
			$xmlString .= "<$root>\n";
			//$xmlString .= "<$key>$value</$key>\n";	// Бывает ли <int>value</int> ? А для gpx - это явная ошибка.
			$xmlString .= "$value\n";
			$xmlString .= "</$root>\n";
		};
	}
	else{	// атрибуты одного объекта
		if(!$nodeOpen){	// объект ещё не начат
			$xmlString = "<$root>\n";	// начнём
			$nodeOpen = true;
		};
		if($key=='@attributes'){
			$xmlString = substr($xmlString,0,strlen($xmlString)-2).' ';	// отрежем последние >\n
			foreach($value as $attrName => $attrValue){
				$xmlString .= "$attrName=\"$attrValue\" ";
			};
			$xmlString .= ">\n";
		}
		elseif(is_array($value)){
				//echo "Рекурсия, key=$key; root=$key; "; print_r($value); echo "\n";
				$xmlString .= json2XMLstring($value,$key,$xmlString);
		}
		else{
			$xmlString .= "<$key>$value</$key>\n";
		};
	}
};
if($nodeOpen) $xmlString .= "</$root>\n";	// завершим объект, если он был начат

return $xmlString;
}; // end function json2XMLstring


function extractFirstJson($string, bool $assoc = true){
$openPos = -1;
$length = 0;
$balance = 0;
$length = strlen($string);
$json = array();

for ($i = 0; $i < $length; $i++) {
	$char = $string[$i];
	if ($char === '{') {
		// Фиксируем начало самого первого блока
		if ($balance === 0) $openPos = $i;
		$balance++;
	} 
	elseif ($char === '}') {
		$balance--;
		// Нашли закрывающую скобку для самого первого открывающего символа
		if ($balance === 0 && $openPos !== -1) {
			$length = $i - $openPos + 1;
			$candidate = substr($string,$openPos,$length);
			try {
				//echo "[extractFirstJson] candidate=$candidate;\n";
				$json = json_decode($candidate, $assoc, 512, JSON_THROW_ON_ERROR);
				$string = substr_replace($string,'',$openPos,$length);
				return array($json,$string);
			}
			catch (\JsonException $e) {
				//echo "[extractFirstJson] Неверный json;\n";
				// Внутри скобок оказался просто текст, а не JSON. 
				// Сбрасываем позицию и продолжаем искать дальше по строке.
				$openPos = -1;
				$length = 0;
			};
		};
	};
};
return array($json,$string);
}; // end function extractFirstJson

?>
