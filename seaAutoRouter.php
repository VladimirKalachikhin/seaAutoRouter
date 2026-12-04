<?php ob_start();
/* v. 0.0.2
Строит маршрут между указанными точками в соответствии с указанными допустимыми глубинам 
и расстояниями до препятствий. 
Точки указываются как маршрут gpx. Проверяются все имеющиеся в файле gpx маршруты (rte), 
но каждый по отдельности.

Маршрут указывается точками и строится между ними. Если указанная точка маршрута не соответствует
критериям, она изымается, и маршрут строится между предыдущей и следующей.
Если начальная или конечная точки маршрута не соответствуют критериям - возвращается пустой маршрут.

Параметры соответствия - допустимая глубина и допустимое расстояние до препятствий - 
могут быть указаны в тексте объекта metadata.desc в виде строки json {"safetyRadius":real,"shallowDepth":real,....}, в метрах.
В json допустимо metadata.safetyRadius и metadata.shallowDepth.

При отсутствии указания shallowDepth и safetyRadius они берутся из файла конфигурации params.php

Кроме того, таким же образом можно переопределить любые переменные из params.php

Возвращается маршрут в обход препятствий в формате gpx.
Если построение было неуспешно, возвращается пусто в случае системных проблем, или
пустой gpx с диагностикой в случае недопустимости начально или конечной точек и отсутствии маршрута.
Коды возврата:
0
1	unknown error
2	not well-formed gpx
3		not well-formed json
4	no rte found in gpx
5		couldn't get the DEM file
6		couldn't get the vmt file
7		couldn't get the pseudo DEM file
10	route not found
11		start point is unsafe
12		finish point is unsafe
20		already run

cat testWay.gpx | php seaAutoRouter.php > testAuto.gpx


*/
ini_set('error_reporting', E_ALL & ~E_NOTICE & ~E_STRICT & ~E_DEPRECATED);
// следует ещё отключить WARNING и убрать из кода @, но это неудобно
//ini_set('error_reporting', E_ALL & ~E_STRICT & ~E_DEPRECATED);
chdir(__DIR__); // задаем директорию выполнение скрипта

require('fIRun.php'); 	// 
if(IRun()){
	error_log("seaAutoRouter.php - The route is processing now.");
	exit(20);
};

require 'fGeodesy.php';
require 'fCommon.php'; 	// 
// Параметры
require 'params.php'; 	// Пользовательские умолчальные значения. Считаем, что там есть строго всёю
extract($defaultOptions);	// 
if(!@$systemOptions['findRouteAlgorithm']) $systemOptions['findRouteAlgorithm'] = 'realFindRoute.php';
if(!@$systemOptions['phpCLIexec']) $systemOptions['phpCLIexec'] = trim(explode(' ',trim(shell_exec("ps -p ".(getmypid())." -o command=")))[0]);	// из PID системной командой получаем командную строку и берём первый отделённый пробелом элемент. Считаем, что он - команда запуска php. Должно работать и в busybox.
extract($systemOptions);	// 
define('SQRT2', 1.41421356237);
// FOR TEST
$safeCount = 0;
$realSafeCount = 0;
$sightCount = 0;
$realSightCount = 0;

// Массив видимостей вида array('x:y-x:y' => true - видимость есть | false - видимости нет)
// Строка 'x:y-x:y' - координаты от к
$DEMsights = array();
// тайлы DEM, полученные из внешнего источника, ключ - строка номера тайла масштаба $DEMzoom
// $tilesCache["$x:$y"]['img'] - img - это уже объект DG
// $tilesCache[$tileNum]['pointCosts'][$point] = float - кеш стоимости прохождения точек этого тайла
$tilesCache = array();	
$safetyRadiusPIX = 0;	// в глобальных пикселях

$msg = ''; $returnCode = 0;
// Ideal for: cat file.txt | php script.php
$gpx = trim(file_get_contents("php://stdin"));

$startTime = hrtime(true);

$gpx = @simplexml_load_string($gpx,null,LIBXML_NOBLANKS | LIBXML_NOENT);
//echo "gpx as xml:"; var_dump($gpx); exit;
if($gpx === false){
	error_log("Given string is not well-formed gpx, no way available.");
	exit(2);
};
// Поскольку в PHP работа с XML - это полная жопа, переводим XML в JSON
$firstAttributes = array('xmlns'=>'http://www.topografix.com/GPX/1/1',
		'xmlns:gpxx'=>'http://www8.garmin.com/xmlschemas/GpxExtensions/v3',
		'xmlns:xsi'=>'http://www.w3.org/2001/XMLSchema-instance',
		'xsi:schemaLocation'=>'http://www.topografix.com/GPX/1/1 http://www.topografix.com/GPX/1/1/gpx.xsd https://www8.garmin.com/xmlschemas/GpxExtensions/v3 https://www8.garmin.com/xmlschemas/GpxExtensions/v3/GpxExtensionsv3.xsd'
	);
$gpx = simplexmlxml2jsonArray($gpx,$firstAttributes);
//echo "gpx as xml:"; print_r($gpx); exit;
// заведём/перепишем все объявленные переменные присланным в файле gpx.
list($descJSON,$descTXT) = extractFirstJson(@$gpx['metadata']['desc']);
extract($descJSON,EXTR_IF_EXISTS | EXTR_OVERWRITE);
$DEMtilesSource = html_entity_decode($DEMtilesSource);
$S57tilesSource = html_entity_decode($S57tilesSource);
// Организуем своё имя кеша псевдоDEM тайлов для получившегося конфига,
// для чего сперва соберём текущий конфиг обратно в массив, а потом получим его хеш.
$currentOptions = array();
foreach($defaultOptions as $key=>$value){
	$currentOptions[$key] = $$key;	// т.е., = значению переменной, имя которой в $key
};
$optHash = hash('crc32b',serialize($currentOptions));
//echo "optHash=$optHash; currentOptions: "; print_r($currentOptions); echo "\n";
$tileCacheDir = "$tileCacheDir/$optHash";
//echo "Data cache for this config is $tileCacheDir/;\n";

if(!isset($gpx['rte'])){
	error_log("No rte found in given gpx, no way available.");
	exit(4);
};
if(array_key_first($gpx['rte'])!==0){	// если там один маршрут, то он и будет один, а не массив маршрутов
	$gpx['rte'] = array($gpx['rte']);
};
//print_r($gpx);	
// Запускаем обработку каждого маршрута в gpx отдельно
$rteProcesses = array();
$descriptorspec = array(
	0 =>array('pipe', 'r'),	// childs stdin
	1 => array('pipe', 'w'),	// childs stdout
	//2 => array('file', "error.txt", "a"),	// childs stderr
	2 => array('pipe', 'w'),	// childs stderr, оно туда пишет, а мы собираемся читать
);

foreach($gpx['rte'] as $rte){
	if(!$rte) continue;	// мало ли, пустой маршрут
	$rte['rtept'] = array_map(function ($point){
		return $point['@attributes'];
	},$rte['rtept']);
	//echo "rte:"; print_r($rte); echo "\n"; exit;
	$rteProcesses[] = array(
		'pipes' => array(),
		'outMessage' => serialize($rte),
		'inMessage' => '',
		'rte' => '',
		'process' => null,
		'result_code' => 1
	);
	$rteProcessesKey = array_key_last($rteProcesses);	// PHP 7.3, но мы уже требуем 7.4

	$options = json_encode($currentOptions,JSON_UNESCAPED_UNICODE);
	//$cmd = "$phpCLIexec checkRoute.php --options='$options'";
	// Запуск массивом, а не строкой, возможен с PHP 7.4, при этом оболочка не запускается, а сразу php.
	$cmd = array("$phpCLIexec", 'checkRoute.php', "--options='$options'");	//

	$rteProcesses[$rteProcessesKey]['process'] = proc_open($cmd, $descriptorspec, $rteProcesses[$rteProcessesKey]['pipes']);
	if(!$rteProcesses[$rteProcessesKey]['process']){	// оно вернёт false, если неуспешно
		error_log("seaAutoRouter.php: ERROR: It is not possible to open process for the checkRoute.php");
		exit(1);
	};
	
	// неблокирующий режим. Иначе оно будет вечно ждать, например, stderr, который сразу
	// готов для чтения, даже если там ничего нет.
	stream_set_blocking($rteProcesses[$rteProcessesKey]['pipes'][0], false);	
	stream_set_blocking($rteProcesses[$rteProcessesKey]['pipes'][1], false);	
	stream_set_blocking($rteProcesses[$rteProcessesKey]['pipes'][2], false);
};

// Передадим данные и будем ждать результатов
$timeout = $findRouteTimeout;
//$timeout = null;	// ждать вечно
//$timeout = 5;
do{	// Будем ждать, когда все они вернут результат
	$inPipes = array();
	$outPipes = array();
	foreach($rteProcesses as $rteProcessesKey => $rteProcess){	// для каждого запущенного внешнего процесса
		if(!is_resource($rteProcess['process'])) continue;	// т.е., оно готово, но мы ждём остальных
		if(is_resource($rteProcess["pipes"][0]) and $rteProcess['outMessage']) $outPipes[] = $rteProcess["pipes"][0]; // будем писать в поток его стандартного ввода
		if(is_resource($rteProcess["pipes"][1])) $inPipes[] = $rteProcess["pipes"][1]; // будем слушать поток его стандартного вывода (чисто для памяти: там лежат переменные, которые являются ссылками на ресурсы)
		if(is_resource($rteProcess["pipes"][2])) $inPipes[] = $rteProcess["pipes"][2]; // будем слушать поток его stderr, потому что внешние процессы у нас -- скрипты php, и stderr собственно скрипта выводится в stdout php
	};
	if(!$inPipes) break;	// слушать больше нечего, все процессы завершились. Писать здесь тоже ничего не должно быть, поэтому и проверять не будем.
	$errPipes = null;

	//echo "Ждём, timeout=$timeout;\n";
	$nStreams = stream_select($inPipes,$outPipes,$errPipes,$timeout);
	//echo "Оборот, nStreams=$nStreams;\n";

	if($nStreams === false){	// какая-то системная проблема
		closeAllProcesses(); // Закрываем всё и обламываемся
		error_log("seaAutoRouter.php: ERROR: Unknown system problems with stream_select()");
		exit(1);
	};
	if($nStreams === 0){	// timeout
		//echo "Таймаут, закругляемся.\n";
		closeAllProcesses(); // Закрываем всё и обламываемся
		error_log("seaAutoRouter.php: Unsuccessful: Route not found by timeout");
		exit(10);
	};
	
	// Запись
	foreach($rteProcesses as $rteProcessesKey => $rteProcess){	// Найдём процесс
		if(!is_resource($rteProcess['process'])) continue;	// этот процесс уже завершился
		//echo "seaAutoRouter.php: rteProcess:"; print_r($rteProcess); echo "\n";;
		if($rteProcess['outMessage'] and in_array($rteProcess['pipes'][0],$outPipes,true)){	// данные есть stdin этого внешнего процесса ждёт данных
			$res = fwrite($rteProcess['pipes'][0],$rteProcess['outMessage']);
			fclose($rteProcess['pipes'][0]);	// закрываем, чтобы оно там поняло, что всё передали
			if($res === false){
				error_log("seaAutoRouter.php: ERROR: It is not possible to send data to the checkRoute.php process");
				exit(1);
			};
   		};
	};

	// Чтение
	foreach($rteProcesses as $rteProcessesKey => &$rteProcess){	// Найдём процесс
		if(!is_resource($rteProcess['process'])) continue;	// этот процесс уже завершился
		if(in_array($rteProcess['pipes'][1],$inPipes,true)){	//  stdout этого внешнего процесса отдаёт какие-то данные
			$msg = stream_get_contents($rteProcess['pipes'][1]);	// оно прочитает всё.
			//echo "Получены данные от rteProcess № $rteProcessesKey размером ".mb_strlen($msg,'8bit')."bit:\n"; //echo "$msg;\n"; exit;
			if($msg) $rteProcess['rte'] .= $msg;	// несмотря на то, что мы читаем с помощью stream_get_contents и должны, по идее, получить всё, видимо, бывают случАи...
			else{	// пришло пусто - внешний процесс завершился?
				//echo "Для rteProcess № $rteProcessesKey закрываем rteProcess['pipes'][1] (stdout).\n";
				if(!proc_get_status($rteProcess['process'])['running']){	// таки да, завершился. Проверка нужна, потому что в $rteProcess['pipes'][1] может уже ничего не быть, а в $rteProcess['pipes'][2] - ещё быть.
					fclose($rteProcess['pipes'][1]);	// тут только закроем этот поток, потому что надо ещё прочитать из $rteProcess['pipes'][2]
				};
			};
		};
		if(in_array($rteProcess['pipes'][2],$inPipes,true)){	//  stderr этого внешнего процесса отдаёт какие-то данные
			$msg = stream_get_contents($rteProcess['pipes'][2]);	// оно прочитает всё.
			//echo "Получено сообщение об ошибке от rteProcess № $rteProcessesKey размером ".mb_strlen($msg,'8bit')."bit:\n"; //echo "$msg;\n";
			if($msg) $rteProcess['inMessage'] .= $msg;	// несмотря на то, что мы читаем с помощью stream_get_contents и должны, по идее, получить всё, видимо, бывают случАи...
			else{	// пришло пусто - внешний процесс завершился?
				//echo "Для rteProcess № $rteProcessesKey закрываем rteProcess['pipes'][1] (stdout).\n";
				if(!proc_get_status($rteProcess['process'])['running']){	// таки да, завершился. Проверка нужна, потому что в $rteProcess['pipes'][1] может уже ничего не быть, а в $rteProcess['pipes'][2] - ещё быть.
					fclose($rteProcess['pipes'][2]);	// тут только закроем этот поток, потому что надо ещё прочитать из $rteProcess['pipes'][1]
				};
			};
		};
		if((!is_resource($rteProcess['pipes'][1])) and (!is_resource($rteProcess['pipes'][2]))){	// этот внешний процесс завершился и все данные получены, потому что оба потока закрыты
			$rteProcess['result_code'] = proc_close($rteProcess['process']);		// Закроем и процесс.
			//echo "Внешний rteProcess № $rteProcessesKey завершился с кодом возврата {$rteProcess['result_code']}\n"; //var_dump($rteProcess); echo "\n"; exit;
			error_log("The external process checkRoute.php No. $rteProcessesKey completed with a return code of {$rteProcess['result_code']}");
			error_log("The process reported:\n{$rteProcess['inMessage']}");
			$rteProcess['rte'] = trim($rteProcess['rte']);
			if(!$rteProcess['rte']) $rteProcess['rte'] = array();
			switch($rteProcess['result_code']){
			case 0:
				//$rteProcess['rte'] = unserialize($rteProcess['rte']);
				$rteProcess['rte'] = json_decode($rteProcess['rte'],true);
				if(!$rteProcess['rte']){
					error_log("seaAutoRouter.php: The data for route No. $rteProcessesKey is unknown.");
					break;
				};
				//echo "seaAutoRouter.php: rteProcess:"; print_r($rteProcess); echo "\n"; exit;
				$rteProcess['rte']['rtept'] = array_map(function ($point){
					return array('@attributes'=>$point);
				},$rteProcess['rte']['rtept']);
				break;
			case 10:	// route not found
				$rteProcess['rte']['desc'] = '{"autoRoute":{"code":10,"message":"Unsuccessful: route not found."}}';
				error_log("seaAutoRouter.php: Unsuccessful: route not found.");
				break;
			case 11:	// start point is unsafe
				$rteProcess['rte']['desc'] = '{"autoRoute":{"code":11,"message":"Unsuccessful: start point is unsafe."}}';
				error_log("seaAutoRouter.php: Unsuccessful: start point is unsafe.");
				break;
			case 12:	// finish point is unsafe
				$rteProcess['rte']['desc'] = '{"autoRoute":{"code":12,"message":"Unsuccessful: finish point is unsafe."}}';
				error_log("seaAutoRouter.php: Unsuccessful: finish point is unsafe.");
				break;
			default:
				error_log("seaAutoRouter.php: Error {$rteProcess['result_code']} when create a route.");
			};
		};
		unset($rteProcess);	// иначе он, б..., не обновляется в следующий раз. См Warning https://www.php.net/manual/en/control-structures.foreach.php
	};
}while(true);
// Модифицируем исходный gpx новыми маршрутами
$gpx['rte'] = array();
foreach($rteProcesses as $rteProcessesKey => $rteProcess){
	$gpx['rte'][$rteProcessesKey] = $rteProcess['rte'];
	if(isset($gpx['rte'][$rteProcessesKey]['desc'])) $gpx['rte'][$rteProcessesKey]['desc'] = htmlentities($gpx['rte'][$rteProcessesKey]['desc']);

	$descJSON['autoRoute'][$rteProcessesKey]['code'] = $rteProcess['result_code'];
	$descJSON['autoRoute'][$rteProcessesKey]['message'] = $rteProcess['inMessage'];
};
//echo "Построенный маршрут: "; print_r($gpx); echo "\n"; exit();

//$gpx['metadata']['desc'] = $descTXT ."\n". json_encode($descJSON,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
$gpx['metadata']['desc'] = $descTXT ."\n". json_encode($descJSON,JSON_UNESCAPED_UNICODE);
$gpx['metadata']['desc'] = htmlentities($gpx['metadata']['desc']);
$gpx = '<?xml version="1.0" encoding="UTF-8" standalone="no" ?>'."\n".json2XMLstring($gpx,'gpx');

ob_end_clean();
//header('Content-Type: application/xml;charset=utf-8;');
echo $gpx;
//file_put_contents('testAuto.gpx',$gpx);
exit(0);




function closeAllProcesses(){
global $rteProcesses;
foreach($rteProcesses as $rteProcessesKey => $rteProcess){
	foreach($rteProcess['pipes'] as $pipe){
		//echo "Закрываем поток "; var_dump($pipe);
		if(is_resource($pipe)) fclose($pipe);
	};
	//echo "Закрываем процесс "; var_dump($rteProcess['process']); print_r(proc_get_status($rteProcess['process'])); echo "\n";
	// Считаем, что процесс был запущен не через cmd, и у нас убъётся сам процесс, а не оболочка, его запустившая.
	if(is_resource($rteProcess['process'])) {
		proc_terminate($rteProcess['process']);
		proc_close($rteProcess['process']);
	};
};
}; // end function closeAllProcesses

?>
