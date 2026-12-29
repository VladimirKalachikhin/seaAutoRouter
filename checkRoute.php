<?php ob_start();
/* Поиск пути для одного gpx rte
Сперва проверяет начальную, конечную и промежуточные точки путём isNodeSafeGeo, что вызывает построение псевдо-DEM
тайла, если его ещё нет.
Потом для каждой пары точек маршрута запускает собственно построение пути путём отдельного процсса findRoute.php

Обмен данными через std в формате serialize.
Параметр: --options, текущие опции.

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
*/
ini_set('error_reporting', E_ALL & ~E_NOTICE & ~E_STRICT & ~E_DEPRECATED);
// следует ещё отключить WARNING и убрать из кода @, но это неудобно
//ini_set('error_reporting', E_ALL & ~E_STRICT & ~E_DEPRECATED);
chdir(__DIR__); // задаем директорию выполнение скрипта

require('fIRun.php'); 	// 
if(IRun()){
	error_log("checkRoute.php - The same route is processing now.");
	exit(20);
};
require 'fGeodesy.php';

require 'params.php'; 	// Пользовательские умолчальные значения. Считаем, что там есть строго всёю
extract($defaultOptions);	// 
//if(!@$systemOptions['findRouteAlgorithm']) $systemOptions['findRouteAlgorithm'] = 'realFindRoute.php';
if(!@$systemOptions['phpCLIexec']) $systemOptions['phpCLIexec'] = trim(explode(' ',trim(shell_exec("ps -p ".(getmypid())." -o command=")))[0]);	// из PID системной командой получаем командную строку и берём первый отделённый пробелом элемент. Считаем, что он - команда запуска php. Должно работать и в busybox.
extract($systemOptions);	// 
$clioptions = getopt("",array('options:'));
$currentOptions = json_decode(@$clioptions['options'],true);
if($currentOptions) extract($currentOptions,EXTR_IF_EXISTS | EXTR_OVERWRITE);	// переписываем умолчалные указанными.
$DEMtilesSource = html_entity_decode($DEMtilesSource);
$S57tilesSource = html_entity_decode($S57tilesSource);
require 'fCommon.php'; 	// Загружать всегда после params.php и презагрузки параметров пользовательскими!
// Организуем своё имя кеша псевдоDEM тайлов для получившегося конфига,
// для чего сперва соберём текущий конфиг обратно в массив, а потом получим его хеш.
$currentOptions = array();
foreach($defaultOptions as $key=>$value){
	$currentOptions[$key] = $$key;	// т.е., = значению переменной, имя которой в $key
};
$mapName = hash('crc32b',serialize($currentOptions));
error_log("Map name for this config is $mapName");

if(!$findRouteTimeout) $findRouteTimeout = 60*60;

// Интернационализация
$appLocales = explode(':',getenv('LANGUAGE'));
// Здесь игнорируются двойные локали (en-US), поэтому американскую локализацию сделать нельзя. Удмуртскую тоже.
$appLocales = array_unique(array_map( function ($l) {return strtolower(explode('_',$l)[0]);},$appLocales));
//echo "<pre>";print_r($appLocales);echo"</pre>"; exit;
foreach($appLocales as $appLocale){	// в порядке убывания предпочтения попробуем загрузить файл интернационализации
	$res = @include("internationalisation/$appLocale.php");
	if($res) break;
};
//$res = '';	// FOR TEST
if(!$res) {
	$appLocale = 'en';
	@include("internationalisation/en.php");
}

// Массив видимостей вида array('x:y-x:y' => true - видимость есть | false - видимости нет)
// Строка 'x:y-x:y' - координаты от к
$DEMsights = array();
$safetyRadiusPIX = 0;	// в глобальных пикселях

$rte = @unserialize(file_get_contents("php://stdin"));
if(!$rte){
	error_log("scheckRoute.php: The input data is unknown.");
	exit(1);
};
//print_r($rte); //exit;

error_log("Check the start and end points");
$startGeo = $rte['rtept'][0];
$endGeo = $rte['rtept'][(count($rte['rtept'])-1)];
//echo "startGeo:"; print_r($startGeo); echo "endGeo:"; print_r($endGeo); echo "\n";
$pixelResolution = pixResolution($startGeo['lat'],$DEMzoom,$DEMtileSize);	// fGeodesy.php
$safetyRadiusPIX = (int)round($safetyRadius/$pixelResolution);	// минимально допустимое расстояние до запрещенной точки (в единицах шага сетки)
error_log("The resolution of the DEM is $pixelResolution meters/pix., safetyRadius in pixels is $safetyRadiusPIX pix.");
//
if(!isNodeSafeGeo($startGeo)) {
	error_log("The starting point of the route is located in unsafe place.");
	exit(11);
};
if(!isNodeSafeGeo($endGeo)) {
	error_log("The ending point of the route is located in unsafe place.");
	exit(12);
};
error_log("\t...done.");
//
error_log("Check intermediate points");
// Если промежуточная точка маршрута не соответствует - просто её удалим, чтобы
// маршрут построился мимо
foreach($rte['rtept'] as $key => $point){
	if(!isNodeSafeGeo($point)){
		//echo "Не соответствует:"; print_r($point); echo "\n";
		unset($rte['rtept'][$key]);
	};
};
$rte['rtept'] = array_values($rte['rtept']);	// перенумеровать, если удалили
//echo "После проверки промежуточных точек rte['rtept']:"; print_r($rte['rtept']); echo "\n"; exit;
error_log("\t...done.");
//
error_log("Build a route");
// Массив пар точек, между которыми ищем путь, в порядке этих точек в rtept
/*/ [] => array(
	'fromGeo'=>jsonString,
	'toGeo'=>jsonString, 
	'route'=>array(),
	'process'=>resource
	'pipes'=>arra()
)
/*/
// Собственно, ищем маршрут путём запуска процедуры построения маршрута между
// каждыми двумя точками исходного.
$pointsPair = array();
$name = @$rte['name'];
$desc = @$rte['desc'];
$cmt = @$rte['cmt'];
$autoRoute = array();	// маршрут для всего rtept, через все точки, в виде просто массива точек
$options = json_encode($currentOptions,JSON_UNESCAPED_UNICODE);
$descriptorspec = array(
	0 =>array('pipe', 'r'),	// childs stdin
	1 => array('pipe', 'w'),	// childs stdout
	//2 => array('file', "error.txt", "a"),	// childs stderr
	2 => array('pipe', 'w'),	// childs stderr, оно туда пишет, а мы собираемся читать
);
// Запустим процессы построения маршрутов - по одному на каждую пару точек исходного маршрута.
for($i=0;$i<count($rte['rtept'])-1;$i++){	// каждую и следующую точку
	$pointsPair[] = array(
		'fromGeo' => json_encode($rte['rtept'][$i],JSON_UNESCAPED_UNICODE),
		'toGeo' => json_encode($rte['rtept'][$i+1],JSON_UNESCAPED_UNICODE),
		'pipes' => array(),
		'outMessage' => '',
		'route' => ''
	);
	end($pointsPair);         // move the internal pointer to the end of the array
	$pairKey = key($pointsPair);  // fetches the key of the element pointed to by the internal pointer
	if(isset($findRouteAlgorithm)){
		//$cmd = "$phpCLIexec findRoute.php --from=".base64_encode($pointsPair[$pairKey]['fromGeo'])." --to=".base64_encode($pointsPair[$pairKey]['toGeo'])." --options=".base64_encode($options)." --algorithm='$findRouteAlgorithm'";
		// Запуск массивом, а не строкой, возможен с PHP 7.4, при этом оболочка не запускается, а сразу php.
		// Декларируется также корректное экранирование, но мы лучше сами...
		$cmd = array("$phpCLIexec", 'findRoute.php', '--from='.base64_encode($pointsPair[$pairKey]['fromGeo']), '--to='.base64_encode($pointsPair[$pairKey]['toGeo']), '--options='.base64_encode($options), "--algorithm=$findRouteAlgorithm");	// здесь --algorithm=$findRouteAlgorithm - без '', потому что они заэкранирутся, б...
	}
	else {
		//$cmd = "$phpCLIexec findRouteP.php --from=".base64_encode($pointsPair[$pairKey]['fromGeo'])." --to=".base64_encode($pointsPair[$pairKey]['toGeo'])." --options=".base64_encode($options);
		$cmd = array("$phpCLIexec", 'findRouteP.php', '--from='.base64_encode($pointsPair[$pairKey]['fromGeo']), '--to='.base64_encode($pointsPair[$pairKey]['toGeo']), '--options='.base64_encode($options));
	};
	// Запустим построение маршрута между этими точками
	//echo "Запускается внешний процесс № $pairKey командой:"; print_r($cmd); echo "\n"; exit;
	//echo "Запускается внешний процесс № $pairKey\n";
	$pointsPair[$pairKey]['process'] = proc_open($cmd, $descriptorspec, $pointsPair[$pairKey]['pipes']);
	if(!$pointsPair[$pairKey]['process']){	// оно вернёт false, если неуспешно
		error_log("checkRoute.php: ERROR: It is not possible to open process for the findRoute|P.php");
		exit(1);
	};
	fclose($pointsPair[$pairKey]['pipes'][0]);	// мы ничего не собираемся передавать процессу
	// неблокирующий режим. Иначе оно будет вечно ждать, например, stderr, который сразу
	// готов для чтения, даже если там ничего нет.
	stream_set_blocking($pointsPair[$pairKey]['pipes'][1], false);	
	stream_set_blocking($pointsPair[$pairKey]['pipes'][2], false);
	//echo "Запущен процесс построения маршрута между парой точек № $pairKey, это ресурс "; var_dump($pointsPair[$pairKey]['process']); echo "\n";
	//
};
//echo "checkRoute.php: Пары точек:"; print_r($pointsPair); echo "\n"; exit;

if($pointsPair){	// если построение маршрутов было запущено (в исходном марщруте могло не быть точек)
	$timeout = $findRouteTimeout;
	//$timeout = null;	// ждать вечно
	//$timeout = 5;
	do{	// Будем ждать, когда все они вернут результат
		$inPipes = array();
		foreach($pointsPair as $pairKey => $pair){	// для каждого запущенного внешнего процесса
			if(!is_resource($pair['process'])) continue;
			if(is_resource($pair["pipes"][1])) $inPipes[] = $pair["pipes"][1]; // будем слушать поток его стандартного вывода (чисто для памяти: там лежат переменные, которые являются ссылками на ресурсы)
			if(is_resource($pair["pipes"][2])) $inPipes[] = $pair["pipes"][2]; // будем слушать поток его stderr, потому что внешние процессы у нас -- скрипты php, и stderr собственно скрипта выводится в stdout php
		};
		if(!$inPipes) break;	// слушать больше нечего, все процессы завершились
		$outPipes = null;	// оно должно быть, но мы ничего не пишем
		//$errPipes = $inPipes;	// если процесс будет кем-то убит - его поток окажется здесь? Нет, туда вообще ничего не попадает.
		$errPipes = null;
		
		//echo "Ждём, timeout=$timeout;\n";
		$nStreams = stream_select($inPipes,$outPipes,$errPipes,$timeout);
		//echo "Оборот, nStreams=$nStreams;\n";
		
		if($nStreams === false){	// какая-то системная проблема
			closeAllProcesses($cmd); // Закрываем всё и обламываемся
			error_log("checkRoute.php: ERROR: Unknown system problems with stream_select()");
			exit(1);
		};
		if($nStreams === 0){	// timeout
			//echo "Таймаут, закругляемся.\n";
			closeAllProcesses($cmd); // Закрываем всё и обламываемся
			error_log("checkRoute.php: Route not found by timeout");
			exit(10);
		};

		// Какие то потоки каких-то процессов имеют данные для чтения
		// Суть - читаем всё с помощью stream_get_contents, потом читаем снова - а там пусто.
		// Если пусто - подозреваем, что внешний процесс завершился. Если да - закрываем поток.
		// И так - для каждого потока. В результате, по видимому, мы считаем всё в любом случае,
		// и закроем потоки и процесс вовремя. Наверно.
		foreach($pointsPair as $pairKey => &$pair){	// Найдём процесс
			//echo "Рассматриваем pair № $pairKey "; var_dump($pair['process']); echo "\n";
			if(!is_resource($pair['process'])) continue;	// этот процесс уже завершился
			//echo "Это ресурс "; var_dump($pair['process']); echo "\n";
			// Проверим потоки
			if(in_array($pair['pipes'][1],$inPipes,true)){	// stdout этого внешнего процесса выдали какие-то данные
				//echo "Читаем данные для пары № $pairKey\n";
				$msg = stream_get_contents($pair['pipes'][1]);	// оно прочитает всё.
				//echo "Получены данные для пары № $pairKey размером ".mb_strlen($msg,'8bit')."bit:\n"; //echo "$msg;\n";
				if($msg) $pair['route'] .= $msg;	// несмотря на то, что мы читаем с помощью stream_get_contents и должны, по идее, получить всё, видимо, бывают случАи...
				else{	// пришло пусто - внешний процесс завершился?
					if(!proc_get_status($pair['process'])['running']){	// таки да, завершился. Проверка нужна, потому что в $pair['pipes'][1] может уже ничего не быть, а в $pair['pipes'][2] - ещё быть.
						//echo "Для пары № $pairKey закрываем pair['pipes'][1] (stdout).\n";
						fclose($pair['pipes'][1]);	// тут только закроем этот поток, потому что надо ещё прочитать из $pair['pipes'][2]
					};
				};
			};
			if(in_array($pair['pipes'][2],$inPipes,true)){	// stderr этого внешнего процесса выдали какие-то данные
				//echo "Читаем сообщение об ошибке для пары № $pairKey\n";
				$msg = stream_get_contents($pair['pipes'][2]);
				//echo "Пришло сообщение об ошибке для пары № $pairKey размером ".mb_strlen($msg,'8bit')."bit:\n"; //echo "$msg;\n";
				if($msg) $pair['outMessage'] .= $msg;
				else{	// пришло пусто - внешний процесс завершился?
					if(!proc_get_status($pair['process'])['running']){	// таки да, завершился.
						//echo "Для пары № $pairKey закрываем pair['pipes'][2] (stderr).\n";
						fclose($pair['pipes'][2]);	// тут только закроем этот поток, потому что надо ещё прочитать из $pair['pipes'][2]
					};
				};
			};
			if((!is_resource($pair['pipes'][1])) and (!is_resource($pair['pipes'][2]))){	// этот внешний процесс завершился и все данные получены, потому что оба потока закрыты
				$ret = proc_close($pair['process']);		// Закроем и процесс.
				//echo "Внешний процесс для пары № $pairKey завершился с кодом возврата $ret\n";// var_dump($pair); echo "\n";
				error_log("The findRoute external process for pair No. $pairKey completed with a return code of $ret");
				error_log("The process reported:\n{$pair['outMessage']}");
				if($ret){	// любой код, отличный от 0 означает, что всё сломалось и дальше строить маршрут нельзя
					error_log("checkRoute.php: ERROR: findRoute process ended with error $ret {$pair['outMessage']} when create a route for pair # $pairKey.");
					exit($ret);
				};
				//echo "Получен маршрут:"; var_dump($pair['route']); echo ";\n";
				$pair['route'] = json_decode(trim($pair['route']),true);
				if(!$pair['route']){	// однако, json там кривой. Что-то не так.
					closeAllProcesses($cmd); // Закрываем всё и обламываемся
					error_log("checkRoute.php: ERROR: For pair # $pairKey findRoute process returned not well formed json.");
					exit(1);
				};
			};
		};
		unset($pair);	// иначе он, б..., не обновляется в следующий раз. См Warning https://www.php.net/manual/en/control-structures.foreach.php
	}while(true);
	// Все процессы построения маршрута между двумя точками завершились успешно.
	// Надо построить результирующий маршрут.
	foreach($pointsPair as $pairKey => $pair){	// 
		if($autoRoute) array_shift($pair['route']);	// удалим первый элемент нового сегмента (кроме первого), ибо он же последний предыдущего.
		$autoRoute = array_merge($autoRoute,$pair['route']);
	};
	//echo "checkRoute.php autoRoute:";print_r($autoRoute); echo "\n";
	closeAllProcesses($cmd); // Закрываем всё. Если нет - будет весело.
};

$desc .= sprintf($commonTXTtemplate,$DEMtilesSource,$DEMzoom,$pixelResolution,$S57tilesSource);
$desc .= sprintf($depthTXTtemplate,$shallowDepth).sprintf($radiusTXTtemplate,$safetyRadius);
$desc .= sprintf($clearanceTXTtemplate,$verticalClearance);
//$cmt .= "\n\n{\"safetyRadius\":$safetyRadius,\"shallowDepth\":$shallowDepth,\"DEMtilesSource\":".htmlentities($DEMtilesSource).",\"DEMzoom\":$DEMzoom}\n";
$desc = htmlentities($desc);
$rte = array('name'=>$name,'desc'=>$desc,'cmt'=>$cmt,'rtept'=>$autoRoute);
error_log("\t...done.");

ob_end_clean();
//echo serialize($rte);
echo json_encode($rte,JSON_UNESCAPED_UNICODE);
exit(0);




function closeAllProcesses($str=''){
global $pointsPair;
foreach($pointsPair as $pairKey => $pair){
	foreach($pair['pipes'] as $pipe){
		//echo "Закрываем поток "; var_dump($pipe);
		if(is_resource($pipe)) fclose($pipe);
	};
	//echo "Закрываем процесс "; var_dump($pair['process']); print_r(proc_get_status($pair['process'])); echo "\n";
	// Считаем, что процесс был запущен не через cmd, и у нас убъётся сам процесс, а не оболочка, его запустившая.
	// Хотя, говорят, можно так: "Отрицательный PID в posix_kill отправляет сигнал всем процессам в группе, где лидером является процесс с этим PID."
	// Оказалось, что всё сложно. Конкретно у меня и сам скрипт, и всё из него запущенное -
	// находятся в одной группе - группе сервера, который запустил скрипт. В результате posix_kill(0,SIGTERM)
	// убивает этот сервер.
	// Для того, чтобы разобраться с группами процессов, нужно расширение pcntl, или системная команда ps.
	// И того и того может не быть. Кроме того, ps имеет разный синтаксис в разных системах.
	// Кроме того, ubuntu, например, запускает каждый php в собственном namespace, и ps -g $pgid
	// эти процессы не показывает.
	// Так что здесь проще запускать через proc_open php мимо оболочки, а там, где оболочка нужна - ну упс.
	
	if(is_resource($pair['process'])) {
		proc_terminate($pair['process']);
		/*/
		$pid = proc_get_status($pair['process'])['pid'];
		//echo "pid=$pid;\n";
		//$res = posix_kill(-$pid,SIGKILL);	// Это бессмысленно, потому что $pid не имеет группы, PGID, а сам входит в группу основного скрипта. И запущенный в этой оболчке скрипт - входит в PGID скрипта, а не оболочки. Жопа.
		//$res = posix_kill(0,SIGTERM);	// а это убъёт все процессы, запущенные из текущего. И таки убивает. Ага, вместе с веб-сервером,в котором этот скрипт работает.
		//$pgid = intval(trim(shell_exec('ps -p '.getmypid().' -o pgid=')));
		$pgid = intval(trim(shell_exec("ps -p $pid -o pgid=")));
		//$groupList = shell_exec("ps -g $pgid -o pid,pgid,cmd");
		$groupList = trim(shell_exec("ps a -o pgid=,pid=,cmd="));
		$groupList = explode("\n",$groupList);
		//print_r($groupList);
		$str = str_replace("'","",$str);	// оболочка убирает одинарные кавычки.  А почему strtr не работает?
		//echo "pgid=$pgid; $str\n\n";
		foreach($groupList as $process){
			list($currpgid,$cirrpid,$cmdstr) = preg_split('/\s+/',trim($process),3);	// делим строку на три части по пробелам
			//echo "$currpgid $cirrpid \n";
			$currpgid = intval(trim($currpgid));
			$cirrpid = intval(trim($cirrpid));
			$cmdstr = trim($cmdstr);
			if($currpgid != $pgid) continue;
			if($cmdstr == $str){
				echo "Мы запускали процесс $cirrpid, его надо убить.\n";
				$res = posix_kill($cirrpid,SIGKILL);
				if($res === false){
					echo "Убийство обломалось: pid=$cirrpid; ".posix_strerror(posix_get_last_error())."\n";
				};
			};
		};
		/*/
		proc_close($pair['process']);
	};
};
}; // end function closeAllProcesses
?>
