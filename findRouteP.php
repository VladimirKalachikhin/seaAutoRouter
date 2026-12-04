<?php ob_start();
/* Ищет путь между двумя точками, указанными географическими координатами $fromGeo,$toGeo
Используется алгоритм A*, запускаемый параллельно с обеих точек до обнаружения взаимной видимости
концов строящихся маршрутов. Потом общий результат сглаживается так же, как в алгоритме Theta.
По построению - маршрут не обязательно кратчайший, потому что видимость может быть достигнута
с любым состоянием концов, не обязательно кратчайшим.
В худшем случае это просто алгоритм A*, если взаимная видимость концов не будет достигнута.
Параметры: 
$fromGeo,$toGeo - координаты в формате array('lat'=>real,'lon'=>real)
$currentOptions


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
require 'params.php'; 	// Пользовательские умолчальные значения. Считаем, что там есть строго всё.
extract($defaultOptions);	// 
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
php findRoute.php  --from='{\"lat\":real,\"lon\":real}' --to='{\"lat\":real,\"lon\":real}' [--options=string]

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
// Заполняется в getTile()
// $tilesCache["$x:$y"]['img'] - img - это уже объект DG
// $tilesCache[$tileNum]['pointCosts'][$point] = float - кеш стоимости прохождения точек этого тайла
$tilesCache = array();	

$pixelResolution = pixResolution($fromGeo['lat'],$DEMzoom,$DEMtileSize);	// fGeodesy.php
$safetyRadiusPIX = (int)round($safetyRadius/$pixelResolution);	// минимально допустимое расстояние до запрещенной точки (в единицах шага сетки)

//var_dump($fromGeo); var_dump($toGeo); echo "\n";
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
// Пересекаемые линией тайлы.
$tiles = array_keys(tilesByStretch(array('from'=>$fromGeo,'to'=>$toGeo),$DEMzoom,$DEMtileSize));	// 'x:y'=>['x'=>,'y'=>]
//error_log("Линия пересекает " . count($tiles) . " тайлов.");
//echo "Понадобятся тайлы tiles:";print_r($tiles);echo "\n"; exit;
//error_log("[findRoute] DEMzoom=$DEMzoom; DEMtileSize=$DEMtileSize;");
//print_r($fromGeo); print_r($toGeo); echo "\n"; exit;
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
// Заполним $tilesCache первым и последним тайлом перед форком.
// Процессам будет передана "ленивая" копия, т.е., фактически $tilesCache останется в одном
// экземпляре, а не в трёх. В трёх он станет, когда потомки запишут в него свои тайлы.
// Но если двух тайлов хватит для построения маршрута - $tilesCache останется в одном экземпляре.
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
// Массив стоимостей и найденный маршрут.
// Массив используется в потомках собственно для поиска пути, а здесь он - только кеш допустимости точек.
// nodeSafe безопасность проверена, или отсутствует, если ещё не проверяли. Это локальный кеш
// собственно проверки глубины + проверка дистанции до опасности
$scores = array();

$currentKeyS = $fromInGlobalPixels['x'].':'.$fromInGlobalPixels['y'];
$currentKeyG = $toInGlobalPixels['x'].':'.$toInGlobalPixels['y'];
// Лучше, наверно, ограничить район поиска пути. Лучше путь не найден, чем вечный его поиск.
// Но всё же больше, чем расстояние, чтобы оно таки могло искать назад.
$maxSearchRadius = 1.5 * distanceToPoint($currentKeyS,$currentKeyG);

$startTime = hrtime(true);
// Создаём первого потомка
// Создаём пару сокетов для первого потомка
$fromStartSockets = null;
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $fromStartSockets);	// Они block
// Создаём процесс первого потомка
$pid = pcntl_fork();
if ($pid === -1) {
	error_log("findRoute.php - unknown ERROR with fork.");
	exit(1);
};
if($pid === 0) {
	// --- Мы в потомке ---
	socket_close($fromStartSockets[0]); // Закрываем сокет - конец трубы со стороны родителя
	$fromStartSockets[0] = null;
	$ret = childProcess('fromStart',$fromStartSockets[1],$fromInGlobalPixels,$toInGlobalPixels,$maxSearchRadius);
	exit($ret);
};
// --- Мы в родителе ---
socket_close($fromStartSockets[1]); // Закрываем сокет - конец трубы со стороны первого потомка. В результате мистическим образом получается труба с сокетами на концах.
$fromStartSockets[1] = null;	// Это, в принципе, не нужно, потому что мы в дальнейшем никогда не обращаемся к этому сокету. Но если - в кретинском PHP 8 нет способа определить, что в переменной - закрытый сокет. Поэтому делаем его не сокет.
// Создаём объект для взаимодействия с потомком
$fromStart = new childConnection($fromStartSockets[0],$pid,function ($data){
																return unserialize($data);
															});

// Создаём второго потомка
// Создаём пару сокетов для второго потомка
$fromGoalSockets = null;
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $fromGoalSockets);	// Они block
// Создаём процесс второго потомка
$pid = pcntl_fork();
if ($pid === -1) {
	error_log("findRoute.php - unnown ERROR with fork.");
	exit(1);
};
if($pid === 0) {
	// --- Мы в потомке ---
	socket_close($fromGoalSockets[0]); // Закрываем сокет - конец трубы со стороны родителя
	$fromGoalSockets[0] = null;
	$ret = childProcess('fromGoal',$fromGoalSockets[1],$toInGlobalPixels,$fromInGlobalPixels,$maxSearchRadius);
	exit($ret);
};
// --- Мы в родителе ---
socket_close($fromGoalSockets[1]); // Закрываем сокет - конец трубы со стороны второго потомка. В результате мистическим образом получается труба с сокетами на концах.
$fromGoalSockets[1] = null;	// Это, в принципе, не нужно, потому что мы в дальнейшем никогда не обращаемся к этому сокету. Но если - в кретинском PHP 8 нет способа определить, что в переменной - закрытый сокет. Поэтому делаем его не сокет.
// Создаём объект для взаимодействия с потомком
$fromGoal = new childConnection($fromGoalSockets[0],$pid,function ($data){
																return unserialize($data);
															});

// Поехали
$dataForChilds = '';
$SocketTimeout = null;	// ждать вечно
$success = false;
while (true) {
	// Содержательные действия
	// Если нет никаких команд потомкам - пошлём потомкам команду получить очередную
	// текущую точку
	if(!$dataForChilds) $dataForChilds = 'more';
	// Обработка полученных данных
	// Первый потомок
	//echo "Начинаем обработку данных потомка fromStart\n";
	// В prepareData конкретному потомку передаётся команда только после того, как от него
	// придёт ответ на предыдущую.
	$preparedData = $fromStart->prepareData($dataForChilds);
	//echo "Первый потомок, preparedData:"; var_dump($preparedData); echo "\n";
	if($preparedData){
		if(is_array($preparedData)){	// от потомка пришёл массив
			$routeS = $preparedData;
			//echo "Получили от потомка fromStart маршрут: \n";// print_r($routeS); echo "\n";
			$lastPoint = $routeS[count($routeS)-1];
			//echo "lastPoint:"; print_r($lastPoint); echo ", она равна последней?:".($lastPoint == $toInGlobalPixels)."\n";
			if($lastPoint == $toInGlobalPixels){	// Последний элемент полученного массива - конечная точка.
				//echo "Маршрут найден путём построения от начала до конца.\n";
				// Завершаем поиск - маршрут построен. Этот потомок уже должен был убиться, но есть ещё один.
				$path = $routeS;
				$dataForChilds = 'enough'; 
				$success = true;
				// Прервём цикл, пусть не отсылая enough. Другие потомки умрут сами. Авотхрен. Они не умрут, а будут вечно ждать команды.
				// Поэтому надо либо команду таки послать, либо убить сокет к потомку. А лучше - и то и то.
				// Но потомок по enough присылает построенный им кусок маршрута, что нам тут не надо.
				// Потэтому нужен ещё один флаг, указывающий, что маршрут построен
				// целиком с одного конца, и не нужно получать кусок с другого конца и объединять.
				// Чтобы этого не делать - мы тут прерываем основной цикл, а в awayChild - убиваем сокет с потомком.
				break;	
			};
		}
		else {	//echo "от потомка пришла строка с очередной текущей точкой\n";
			$currentKeyS = $preparedData;
			// Это не может быть конечная точка маршрута - иначе потомок бы уже прислал маршрут.
		};
	}		
	elseif($preparedData === false){	// потомок сообщил, что путь не найден
		// Завершаем поиск - маршрут не найден. Этот потомок уже должен был убиться, но есть ещё один.
		$dataForChilds = 'enough'; 
		$success = false;
		// Прервём цикл, пусть не отсылая enough. 
		break;	
	};
	//echo "От потомка fromStart получили и обработали данные:";var_dump($preparedData);

	// Второй потомок
	//echo "Начинаем обработку данных потомка fromGoal\n";
	// В prepareData конкретному потомку передаётся команда только после того, как от него
	// придёт ответ на предыдущую.
	$preparedData = $fromGoal->prepareData($dataForChilds);
	//echo "Второй потомок, preparedData:"; var_dump($preparedData); echo "\n";
	if($preparedData){
		if(is_array($preparedData)){	// от потомка пришёл массив
			$routeG = $preparedData;
			//echo "Получили от потомка fromGoal маршрут: \n";// print_r($routeG); echo "\n";
			$lastPoint = $routeG[count($routeG)-1];
			//echo "lastPoint:"; print_r($lastPoint); echo ", она равна первой?:".($lastPoint == $fromInGlobalPixels)."\n";
			if($lastPoint == $fromInGlobalPixels){	// Последний элемент полученного массива - конечная точка.
				//echo "Маршрут найден путём построения от конца до начала.\n";
				// Завершаем поиск - маршрут построен. Этот потомок уже должен был убиться, но есть ещё один.
				$path = $routeG;
				$dataForChilds = 'enough'; 
				$success = true;
				// Прервём цикл, пусть не отсылая enough. 
				break;	
			};
		}
		else {	//echo "от потомка пришла строка с очередной текущей точкой\n";
			$currentKeyG = $preparedData;
			// Это не может быть конечная точка маршрута - иначе потомок бы уже прислал маршрут.
		};
	}		
	elseif($preparedData === false){	// потомок сообщил, что путь не найден
		// Завершаем поиск - маршрут не найден. Этот потомок уже должен был убиться, но есть ещё один.
		$dataForChilds = 'enough'; 
		$success = false;
		// Прервём цикл, пусть не отсылая enough.
		break;	
	};
	//echo "От потомка fromGoal получили и обработали данные:";var_dump($preparedData);


	// Проверяем видимость между концами строящегося пути
	if($dataForChilds == 'more'){	// Проверяем видимость, только если потомок отвечает на more.
		if(lineOfSight($currentKeyS,$currentKeyG,$scores)){
			sscanf($currentKeyS, "%d:%d", $xS, $yS);	// эта штука радикально быстрей explode
			sscanf($currentKeyG, "%d:%d", $xG, $yG);	// эта штука радикально быстрей explode
			//echo "Видимость достигнута из точки "; print_r(globalPixelsToGeo(array('x'=>$xS,'y'=>$yS),$DEMzoom,$DEMtileSize)); echo " в точку "; print_r(globalPixelsToGeo(array('x'=>$xG,'y'=>$yG),$DEMzoom,$DEMtileSize)); echo "\n"; 
			//echo "Посылаем enough\n";
			$dataForChilds = 'enough'; // Завершаем поиск - цель достигнута
		};
	}
	else {
		if(isset($routeS) and isset($routeG)){	// в конце-концов пришли маршруты от обеих потомков
			//echo "с начала ".count($routeS)." точек, с конца - ".count($routeG)." точек.\n";
			//$path = $routeS;
			$path = array_merge($routeS, array_reverse($routeG));
			// Надо ли здесь сглаживание? Маршруты с двух концов уже сглажены, между ними - прямая. Сглаживание
			// здесь потребует повторного определения допустимости точек маршрутов, ибо здесь этой информации нет.
			// С другой стороны, сглаживание здесь может уничтожить какие-нибудь нелепые углы.
			//$path = array_values(smoothing($path,$scores));	
			//$path = array_values(superSmoothing($path,$scores));	// 
			error_log("The meeting has been reached, and a path of ".count($path)." points has been created."); 
			$success = true;
			break;	// Всё, прерываем цикл. Что там у потомков - уже не важно.
		};
	};
	//
	// Коммуникация
	$socksRead = array();
	$socksWrite = array();
	// Если это открытый сокет. В идиотском PHP 8 так.
	// Гы. Внезапно, socket_get_option для закрытого сокета - PHP Fatal error:  Uncaught Error: socket_get_option(): Argument #1 ($socket) has already been closed
	// И socket_select с закрытым сокетом - тоже Fatal error.
	// Кретинизм авторов PHP 8 не имеет границ.
	//if(socket_get_option($fromStartSockets[0], SOL_SOCKET, SO_TYPE)) $socksRead[] = $fromStartSockets[0];
	// В результате надо вручную пасти состояние сокетов.
	
	// Соберём сокеты для прослушивания
	$fromStart->readPopulate();
	$fromGoal->readPopulate();
	
	if(!$socksRead) {
		echo "Потомков нет, всё кончено. success=$success;\n";
		break;	
	};

	// Соберём сокеты для отправления
	$fromStart->writePopulate();
	$fromGoal->writePopulate();
	// Соберём сокеты, аварию в которых будем воспринимать
	$socksError = null;

	///echo "\nЖдём сокеты\n";
	//echo "Перед Имеется $num_changed_sockets сокетов, в socksRead - ".count($socksRead).", в socksWrite - ".count($socksWrite)."\n";
	$num_changed_sockets = socket_select($socksRead, $socksWrite, $socksError, $SocketTimeout); 	// должно ждать
	//echo "Дождались или таймаут\n";
	//echo "После Имеется $num_changed_sockets сокетов, в socksRead - ".count($socksRead).", в socksWrite - ".count($socksWrite)."\n";
	
	// таймаут
	if(!$num_changed_sockets){	
		echo "Таймаут.\n";
		continue;
	};

	// Пишем
	//echo "Начинаем запись данных в сокет fromStart.\n";
	$fromStart->writeData();
	//echo "Начинаем запись данных в сокет fromGoal.\n";
	$fromGoal->writeData();

	// Читаем
	//echo "Начинаем получение данных из сокета fromStart.\n";
	$fromStart->readData();
	//echo "Начинаем получение данных из сокета fromGoal.\n";
	$fromGoal->readData();

};

//echo "\nПошлём запрос первому потомку - как он?\n";
$fromStart->awayChild();
//echo "\nПошлём запрос второму потомку - как он?\n";
$fromGoal->awayChild();

$endTime = hrtime(true);
error_log("findRoute.php For time ".(($endTime-$startTime)/1000000000)." sec.");
error_log("findRoute.php Consume ".(memory_get_peak_usage(true)/1024)." Kb of memory");

ob_end_clean();
//header('Content-Type: application/xml;charset=utf-8;');
if($success){
	$path = array_map(function ($poinInGlobalPixels){	// перекатаем из пиксельных в географические координаты
		global $DEMzoom,$DEMtileSize;
		return globalPixelsToGeo($poinInGlobalPixels,$DEMzoom,$DEMtileSize);
	},$path);
	echo json_encode($path,JSON_UNESCAPED_UNICODE);
	exit(0);
}
else{
	error_log("findRoute.php: route from {$clioptions['from']} to {$clioptions['to']} not found");
	exit(10);
};








function childProcess($name,$socket,$start,$goal,$maxSearchRadius){
/* Поиск пути алгоритмом A

Сразу: ждёт команды.
Получает команду отдать текущую точку или завершить.
если отдать текущую точку:
	Отдаёт текущую точку или, если достигнут финиш, маршрут.
	Если финиш не достигнут, вычисляет окружение и следующую текущую точку.
если завершить:
	Завершается.
*/
global $realSightCount,$sightCount; // FOR TEST
global $realSafeCount,$safeCount;	// FOR TEST
ob_start();	// Мистическим путём оно работает внутри функции, но не вне - в форкнутом процессе.
// Массив стоимостей и найденный маршрут.
// Реально это в основном локальный массив потомка.
// pointKey => array('gScore'=>real,'closedSet'=>bool, nodeSafe=>bool|null, parent=>cameFrom, ключ-координаты предка)
// gScore фактическая стоимость пути (расстояние, число шагов) от начала до каждой (просмотренной) точки
// closedSet проверенная точка: те, вся окрестность которых проверена
// parent	как бы результат: предок, стоимость пути через который минимальна
// nodeSafe безопасность проверена, или отсутствует, если ещё не проверяли. Это локальный кеш
// собственно проверки глубины + проверка дистанции до опасности
global $scores;
error_log("Calculating the route between two points using the Parallel Double A* algorithm with smoothing");
// узлы, требующие просмотра. Очередь с приоритетом.
// Вокруг этой очереди - все пляски. pointKey => f(point)
// Кроме того, её нужно быстро сортировать по значению.
// f(x) = g(x) + h(x), стоимость пути от начальной точки плюс эвристика.
// f(x), ожидаемая полная стоимость пути через точку
$openSet = array();	
// Окрестность точки, в которой будем вычислять. 8 направлений
$neighbors = [[-1,-1],[0,-1],[1,-1],[-1,0],[1,0],[-1,1],[0,1],[1,1]];

// Заносим начальную точку
$currentKey = "{$start['x']}:{$start['y']}";
$scores[$currentKey] = array();
$scores[$currentKey]['gScore'] = 0;
$scores[$currentKey]['parent'] = $currentKey;	// у начальной точки предок - она сама. Тогда у каждой точки всегда есть предок, и не надо проверять.

$openSet[$currentKey] = $scores[$currentKey]['gScore'] + heuristic($start,$goal);	// 

$doMainLoop = true;
$maxLoops = 10;	// FOR TEST
$loops = 0;	// FOR TEST
while($doMainLoop) {
	// ждём команды от родителя. Предполагается, что она кончается \n
	// Команда от родителя короткая, и она точно влезет в 4096 байт. Но ведь когда-нибудь не влезет же...
	//echo "Потомок $name: Читаем из сокета родителя.\n";
	$data = @socket_read($socket,4096,PHP_NORMAL_READ);
	//echo "Потомок $name: Прочитали от родителя ".(mb_strlen($data,'8bit'))." байт.\n";
	if($data === false){	// родитель умер или закрыл соединение
		//echo "$name Всё умерло. Умрём и мы.\n";
		socket_close($socket);
		exit(1);
	};
	$data = trim($data);
	/*/
	if($loops>=$maxLoops) {	// FOR TEST
		$data = 'enough';
		echo "Потомок $name: Завершаем потомка тестовым способом.\n";
	};
	$loops++;	// FOR TEST
	/*/
	// Содержательная деятельность
	//echo "Потомок $name: Родитель сказал: $data\n";
	switch($data){
	case 'enough':	//echo "Потомок $name: родитель сказал, что хватит\n";
		// Нужно подготовить и отправить предыдущий маршрут, потому что именно на него родитель сказал enough
		$path = reconstructRoute($scores,$previousKey);
		$path = smoothing($path,$scores);	// сглаживание: и меньше отсылать, а главное $scores свой в этом процессе.
		$path = superSmoothing($path,$scores);	// Ещё лучше убирает лишние загогулины, но дольше. Можно вообще использовать только superSmoothing, но это очень долго.
		$processedData = $path;
		$doMainLoop = false;	// оно отправит и завершит основной цикл.
		break;
	case 'more':	//echo "Потомок $name: родитель сказал давать следующую\n";
		//echo "Потомок $name: openSet:"; print_r($openSet); echo "\n";
		if(empty($openSet)){	echo "Потомок $name: а больше нету: путь не найден\n";
			$processedData = false;
			$doMainLoop = false;	// оно отправит и завершит основной цикл.
			break;	// case
		};
		$previousKey = $currentKey;
		$currentKey = key($openSet);	// ключ первого элемента
		$processedData = $currentKey;
		array_shift($openSet);	// удалим первый элемент очереди
		sscanf($currentKey, "%d:%d", $cx, $cy);	// эта штука радикально быстрей explode
		// Достигли цели
		if (($cx == $goal['x']) and ($cy == $goal['y'])) {
			$path = reconstructRoute($scores,$currentKey);
			$path = smoothing($path,$scores);	// сглаживание: и меньше отсылать, а главное $scores свой в этом процессе.
			$path = superSmoothing($path,$scores);
			//error_log("Потомок $name: Цель достигнута, создан путь длиной в ".count($path)." точек.");
			$processedData = $path;
			$doMainLoop = false;	// оно отправит и завершит основной цикл.
		};
		break;
	default:	// неизвестная команда
		continue 2;	// игнорируем неизвестную команду
	};

	// Отправляем результат
	$msg = serialize($processedData) . "\n";	// там ждут, что конец передачи обозначен \n
	$msgLen = mb_strlen($msg,'8bit');
	//echo "Потомок $name: Пишем в сокет родителю $msgLen байт.\n";
	//echo "Потомок $name: msg=|$msg|\n";
	$res = @socket_write($socket, $msg, $msgLen);
	//$res = socket_write($socket, $msg);
	if($res === false) { 	// родитель умер
		//echo "Потомок $name: Не хочет принимать! Умрём.\n";
		socket_close($socket);
		exit(1);
	}
	elseif($res <> $msgLen){	// родитель не принял всё. У него проблемы?
		error_log("Child $name: Not all data was writed to socket by: " . socket_strerror(socket_last_error($sock)));
		socket_close($socket);
		exit(1);
	};
	
	// Продолжаем содержательную деятельность
	//if($doMainLoop === false) break;	// прервём основной цикл. Это не нужно, но такая маленькая оптимизация.

	// пометим текущую точку как проверенную
	// Это даёт возможность избежать её от повторной проверки, что избавляет от зацикливания.
	$scores[$currentKey]['closedSet'] = true;	
	
	// Ограничение бесконечности: проверяем дистанцию от старта
	$distFromStart = distanceToPoint($currentKey, $start['x'].':'.$start['y']);
	if ($distFromStart > $maxSearchRadius) {
		continue; // Пропускаем узлы за пределами лимита
	};
	//
	foreach ($neighbors as $offset) {	// Для каждой точки, соседней с текущей
		//echo "[realFindRouteTheta] offset: ";print_r($offset);"\n";
		$nx = $cx + $offset[0];
		$ny = $cy + $offset[1];
		$neighborKey = "{$nx}:{$ny}";
		
		if(@$scores[$neighborKey]['closedSet']) continue;	// если точка в closed, то через неё уже лежит какой-то путь
		// точка не в closed, и ещё не проверялась
		if(!isset($openSet[$neighborKey])){
			$scores[$neighborKey]['gScore'] = INF;
			$scores[$neighborKey]['parent'] = NULL;
		};
		
		// Проверка допустимости
		// В tilesCache кешируется обстоятельство проходимости точки на карте как таковой, 
		// т.е., наличие или отсутствие препятствия.
		// В scores - обстоятельство допустимости точки маршрута, т.е., с учётом расстояния до препятствия.
		$safeCount ++;
		if(!isset($scores[$neighborKey]['nodeSafe'])) {
			$scores[$neighborKey]['nodeSafe'] = IsNodeSafe($nx, $ny);
		};
		if(!$scores[$neighborKey]['nodeSafe']){
			// исключаем точку окружения и из дальнейшей проверки, и из кандидатов на точку пути
			$scores[$neighborKey]['closedSet'] = true;	
			continue;
		};
		//
		// ComputeCost
		// Path 2 Считаем, что видимость от предка текущей точки к точке окружения есть
		// Дистанция до точки окружения как дистанция до предка текущей точки + 
		// дистанция от предка текущей до точки окружения по прямой.
		$c = (($offset[0] != 0) and ($offset[1] != 0)) ? SQRT2 : 1.0;	// это расстояние в предположении, что соседняя точка рядом с текущей.
		//$c = distanceToPoint($neighborKey, $currentKey);	// это гораздо медленней
		$tentative_gScore = $scores[$currentKey]['gScore'] + $c;
		if($tentative_gScore < $scores[$neighborKey]['gScore']){
			$scores[$neighborKey]['parent'] = $currentKey;
			$scores[$neighborKey]['gScore'] = $tentative_gScore;

			$openSet[$neighborKey] = $scores[$neighborKey]['gScore'] + heuristic(array('x'=>$nx, 'y'=>$ny),$goal);
		};
	};	// конец просмотра соседних точек
	asort($openSet);	// сортировка по значению, сохраняет ключи и ставит указатель на первый элемент
};
//echo "Потомок $name: Жизнь прожита!\n";
socket_close($socket);
ob_end_clean();
exit(0);
}; // end function childProcess






class childConnection {
// Нужно и command и флаг commandSended, потому что по наличию command сокет отправляется
// на запись, и, чтобы этого не было, command обнуляется. Тогда и нужен флаг commandSended,
// чтобы знать, что команда была, и надо ждать ответа.
// Т.е., если пусто и command и commandSended и inData - команда не была отправлена.
// Если пусто command и inData, но не commandSended - команда отпралена, ждём ответа.
// Если пусто command, но есть commandSended и inData - ответ получен.
private $command;
private $commandSended;
private $inData;
private $socket;
private $childProcessPID;

private $dataHandler;	// это просто свойство: переменная без значения

function __construct($socket,$pid,callable $dataHandler=null){
	$this->socket = $socket;
	$this->childProcessPID = $pid;
	// присваиваем свойству функцию. Свойство от этого методом не становится.
	// Цирк этот нужен потому, что в PHP функцию переопределить невозможно нигде и никак. А метод -
	// это функция.
	if(is_callable($dataHandler)) {
		//echo "[__construct] Устанавливаем свой обработчик данных\n";
		$this->dataHandler = $dataHandler;	
	}
	else $this->dataHandler = function ($data){return $data;};
} // end function __construct

public function prepareData($dataForChild){
$preparedData = null;
if($this->commandSended){	// команда была послана
	$this->command = '';	// установим, что нечего посылать
	if($this->inData){	// от потомка пришли данные в ответ на команду, на прошлом обороте.
		
		// Тут что-то делаем с полученными данными
		// А тут мы содерживое переменной выполняем как функцию с помощью древнего костыля,
		// специально для этого предназначенного. Он решает все проблемы, но не является ли он eval?
		// При этом 
		//$preparedData = $this->dataHandler($this->inData);
		// не работает с PHP Fatal error:  Uncaught Error: Call to undefined method
		// когда как в нормальном, не "объектном" коде, такой фокус работает.
		$preparedData = call_user_func($this->dataHandler,$this->inData);
		//echo "[childConnection::prepareData] preparedData=$preparedData;\n"; exit;
		
		$this->inData = '';
		$this->commandSended = false;	// т.е., данные получили, надо слать следующую команду

		// Посылаем потомкам новую команду
		if($dataForChild){	// есть данные для потомков
			//echo "Есть данные для потомков, записываем для отсылки потомку.\n";
			$this->command = $dataForChild;
			$this->commandSended = true;	// обозначим, что мы положили данные для отсылки
		};
	};
}
else {	// Ещё не посылали команду $msg
	// Посылаем потомкам новую команду
	if($dataForChild){	// есть данные для потомков
		//echo "Есть данные для потомков, записываем для отсылки потомку.\n";
		$this->command = $dataForChild;
		$this->commandSended = true;	// обозначим, что мы положили данные для отсылки
	};
};
return $preparedData;
} // end function prepareData

public function readData(){
global $socksRead;
// Есть ли требуемый сокет в сокетах, готовых для чтения?
if(array_search($this->socket,$socksRead)!==false){	// Будет работать и в дебильном PHP 8, и в нормальных версиях.
	$this->inData = '';
	$buf = '';
	do{
		//echo "Ждём из сокета\n";
		// Получаем всё за один раз?
		// Есть подозрение, что библиотека решает эту проблему, и socket_read работает
		// так же, как stream_get_contents. Но это не точно.
		// 
		$buf = @socket_read($this->socket,2048,PHP_NORMAL_READ);	
		//echo "Получили из сокета ";var_dump($buf);echo"\n";
		if($buf===false){	// с сокетом проблемы
			//echo "Чтение из сокета закончилось false, сокет умер.\n";
			socket_close($this->socket);
			$this->socket = null;
			break;
		};
		$this->inData .= trim($buf);
		if(substr($buf,-1)==="\n") break;
	}while($buf);	// Будет крутиться, пока не будет принята пустая строка
	//echo "Завершилось получение данных из сокета, получено ".mb_strlen($this->inData,'8bit')." байт.\n";
};
} // end function readData

public function writeData(){
global $socksWrite;
if($this->command){	// Есть что писать
	// Есть ли требуемый сокет в сокетах, готовых для записи?
	if(array_search($this->socket,$socksWrite)!==false){	// Будет работать и в дебильном PHP 8, и в нормальных версиях.
		$msg = $this->command."\n";	// там ждут, что конец передачи обозначен \n
		$msgLen = mb_strlen($msg,'8bit');

		//echo "[childConnection::writeData] Пишем в сокет потомка $msgLen байт. |$msg|\n";
		$res = @socket_write($this->socket, $msg, $msgLen);
		if($res === false) { 	// клиент умер
			error_log("[childConnection::writeData] Failed to write data to socket by: " . socket_strerror(socket_last_error($this->socket)));
			socket_close($this->socket);
			$this->socket = null;	// поскольку в говёном PHP 8 нет способа узнать, что сокет закрыт, делаем его не сокет.
		}
		elseif($res <> $msgLen){	// клиент не принял всё. У него проблемы?
			error_log("[childConnection::writeData] Not all data was writed to socket by: " . socket_strerror(socket_last_error($sock)));
			socket_close($this->socket);
			$this->socket = null;
		};
	};
};
} // end function writeData

public function awayChild(){
// Закрывая сокет, мы подаём дочернему процессу сигнал умереть. Правильно было бы послать ему enough, но в этом случае
// потомок вернёт кусок построенного им пути, что не надо в случае, если путь уже построен другим потомком.
// Чтобы не отслеживать это обстоятельство отдельно - мы тупо прерываем коммуникацию с потомком.
if($this->socket) socket_close($this->socket);	// Из-за говёного PHP 8 мы ранее сделали закрытый сокет не сокетом, и теперь можно узнать, что оно не сокет.
//echo "[awayChild] Посылаем запрос о состоянии потомка {$this->childProcessPID}\n";
$ret = pcntl_waitpid($this->childProcessPID,$status,0,$rusage);
if ($ret === -1) {
	$errNo = pcntl_get_last_error();
	$errMsg = pcntl_strerror($errNo);
	error_log("[awayChild] PARENT pcntl_waitpid FAILED ({$errNo}): {$errMsg}\n");
}
elseif ($ret === 0) {
	echo "[awayChild] No exited children.\n";
}
elseif (pcntl_wifexited($status)) {
	echo "[awayChild] Child PID {$ret} exited with status: " . pcntl_wexitstatus($status) . "\n";
	//var_dump($rusage);
}
else{
	echo "[awayChild] Child PID {$ret} was terminated by signal: " . pcntl_wtermsig($status) . "\n";
};
} // end function awayChild

public function readPopulate(){
global $socksRead;
if($this->socket) $socksRead[] = $this->socket;
} // end 

public function writePopulate(){
global $socksWrite;
if($this->command and $this->socket) {
	//echo "[childConnection::writePopulate] Есть сообщение для\n";
	$socksWrite[] = $this->socket;	// Есть сообщение для
};
} // end function writePopulate

}; // end class childConnection

?>
