<?php
$defaultOptions = array(
"DEMtilesSource" => "https://tiles.openwaters.io/seascape/{z}/{x}/{y}.webp",
//"DEMtilesSource" => "http://192.168.10.10/tileproxy/tiles.php?z={z}&x={x}&y={y}&r=openwaters.DEM",
// Размер тайла файла DEM
//"DEMtileSize" => 256,
"DEMtileSize" => 512,
// тайла DEM. Масштаб 12 соответствует обычной точности карты и точности бытовых приёмников ГПС.
// Масштаб 11 приемлем на практике, и ускоряет вычисление маршрута в десять раз.
"DEMzoom" => 12, // The zoom of 12 corresponds to the usual accuracy of the map and the accuracy of household GNSS receivers.
	// Zoom 11 is acceptable in practice, and speeds up route calculation tenfold.

"S57tilesSource" => "https://onlinemaps.skippo.cloud/s57_20250829/{z}/{x}/{y}.mvt",
//"S57tilesSource" => "http://192.168.10.10/tileproxy/tiles.php?z={z}&x={x}&y={y}&r=skippo",
//"S57tilesSource" => "http://192.168.10.10/tileproxy/tiles.php?z={z}&x={x}&y={y}&r=OpenDataCharts",
//"S57tilesSource" => "http://192.168.10.10/tileproxy/tiles.php?z={z}&x={x}&y={y}&r=openwaters.seamap",
// тайла S-57 Следует указывать максимальный имеющийся масштаб.
"S57zoom" => 13, // S-57 zoom. The maximum available scale should be specified.

"safetyRadius" => 50,	// минимально допустимое расстояние до запрещенной точки, м.
"shallowDepth" => 5,	// мелководье, м.
"verticalClearance" => 13,	// вертикальный габарит, м.
);
$systemOptions = array(
//	Хранилище тайлов, каталог в файловой системе. Обычно -- ссылка на специальный раздел.
"tileCacheDir" => 'tiles', 	// tile storage directory, in filesystem. Link is good idea.
// Время, через которое подготовленные данные считаются протухшими, сек. Для того, чтобы сохранять соответствие с обновляющимися картами.
"ttl" => 86400*15, // Cache timeout in seconds. To maintain alignment with the updated maps.

// Собственно реализация алгоритма поиска пути между двумя точками
// Auto route algorithm
//"findRouteAlgorithm" => "realFindRouteDoubleA.php",	// быстро, но грубо Fast, but rough
//"findRouteAlgorithm" => "realFindRouteA.php",	// Традиционный алгоритм, гарантирующий кратчайший маршрут. A traditional algorithm that guarantees the shortest route.
//"findRouteAlgorithm" => "realFindRouteLazyTheta.php",	// медленно, но гладко Slow but smooth

// Максимальное время построения маршрута. Чтобы он не строился вечно, когда район большой, а пути нет.
// Maximum route building time. So that it doesn’t take forever when the area is large and there’s no path.
"findRouteTimeout" => 60*60,	//

// Строка запуска росредством web-запроса с помощью autoRouterRUN.php Например, из GaladrielMap.
// В качестве web-сервера достаточно встроенного в PHP сервера: php -S 0.0.0.0:8080, если научить его отдавать заголовки CORS.
// Основная цель - указать местонахождение исходного и результирующего файлов, там, где их найдёт
// вызвавшая autoRouterRUN.php программа.
// The string (sprintf() template) for launching via web request using autoRouterRUN.php For example, from GaladrielMap.
// A built-in PHP server is sufficient as a web server: php -S 0.0.0.0:8080, if you teach it to send CORS (must die) headers.
// The main goal is to specify the location of the source and destination files,
// where the program that called autoRouterRUN.php will find them.
"webRUN" => "cat route/{sourcegpx} | {php} seaAutoRouter.php > route/{targetgpx}",

// Ситемные параметры System
// Вызов php из командной строки
// Определить команду php можно так:
//	$phpCLIexec = trim(explode(' ',trim(shell_exec("ps -p ".(getmypid())." -o command=")))[0]);	// из PID системной командой получаем командную строку и берём первый отделённый пробелом элемент. Считаем, что он - команда запуска php. Должно работать и в busybox.
// но но только в cli. tiles.php запускается из-под Apache2, и оттуда невозможно узнать,
// какая строка запуска cli php.
//"phpCLIexec" => 'php-cli', 	// php-cli executed name on your OS
"phpCLIexec" => 'php', 	// php-cli executed name on your OS
);
?>
