<?php
/**/
function realFindRoute($start,$goal,$maxSearchRadius = 1024){
/* Поиск пути алгоритмом Double A* со сглаживанием */
global $realSightCount,$sightCount;
error_log("Calculating the route between two points using the Double A* algorithm with smoothing");
// Считается, что начальная и конечная точки былы проверены заранее
//if (!isNodeSafe($start['x'],$start['y']) or !isNodeSafe($goal['x'],$goal['y'])) {
//	return false;
//};
// узлы, требующие просмотра. Очередь с приоритетом.
// Вокруг этой очереди - все пляски. pointKey => f(point)
// Кроме того, её нужно быстро сортировать по значению.
// f(x) = g(x) + h(x), стоимость пути от начальной точки плюс эвристика.
// f(x), ожидаемая полная стоимость пути через точку
$openSetS = array();	// Очередь с приоритетами, Открытый список: массив вида ['key' => 'x_y', 'f' => float]
$openSetG = array();	// Очередь с приоритетами, Открытый список: массив вида ['key' => 'x_y', 'f' => float]
// Массив стоимостей и найденный маршрут.
// В результате всё вернулось в локальный массив.
// pointKey => array('gScore'=>real,'closedSet'=>bool, nodeSafe=>bool|null, parent=>cameFrom, ключ-координаты предка)
// Эти сведения нужны только для конкретного вычисления пути, поэтому это локальный массив
// gScore фактическая стоимость пути (расстояние, число шагов) от начала до каждой (просмотренной) точки
// closedSet проверенная точка: те, вся окрестность которых проверена
// parent	как бы результат: предок, стоимость пути через который минимальна
// nodeSafe безопасность проверена, или отсутствует, если ещё не проверяли. Это локальный кеш
// собственно проверки глубины + проверка дистанции до опасности
$scores = array();

// Начальная точка
$keyS = "{$start['x']}:{$start['y']}";
$scores[$keyS]['gScore'] = 0;
$scores[$keyS]['parent'] = $keyS;	// у начальной точки предок - она сама. Это критерий, кроме того, предок всегда есть.
$openSetS[$keyS] = $scores[$keyS]['gScore'] + heuristic($start,$goal);	// 
// Конечная точка
$keyG = "{$goal['x']}:{$goal['y']}";
$scores[$keyG]['gScore'] = 0;
$scores[$keyG]['parent'] = $keyG;	// у начальной точки предок - она сама. Это критерий, кроме того, предок всегда есть.
$openSetG[$keyG] = $scores[$keyG]['gScore'] + heuristic($goal,$start);	// 

//error_log("[realFindRouteTheta] Ищем путь из $keyS в $keyG");
$currentKeyG = $keyG;
do {
	// С начала
	asort($openSetS);	// сортировка по значению, сохраняет ключи и ставит указатель на первый элемент
	$currentKeyS = key($openSetS);	// ключ первого элемента
	array_shift($openSetS);	// удалим первый элемент очереди
	/*/ Встреча
	$sightCount ++;
	if(lineOfSight($currentKeyS,$currentKeyG,$scores)){
		//echo "Встреча достигнута с начала. currentKeyS=$currentKeyS; currentKeyG=$currentKeyG;\n";
		$routeS = reconstructRoute($scores,$currentKeyS);
		$routeG = reconstructRoute($scores,$currentKeyG);
		//echo "routeS "; print_r($routeS[0]); print_r($routeS[count($routeS)-1]);
		//echo "routeG "; print_r($routeG[0]); print_r($routeG[count($routeG)-1]);
		$path = array_merge($routeS, array_reverse($routeG));
		$path = smoothing($path,$scores);
		$path = superSmoothing($path,$scores);
		error_log("The meeting has been reached from start, and a path of ".count($path)." points has been created."); 
		return  array(true,$path);
	};
	/*/
	//
	sscanf($currentKeyS, "%d:%d", $cx, $cy);
	if (($cx == $goal['x']) and ($cy == $goal['y'])) {
		//echo "Цель достигнута с начала, currentKey=$currentKeyS;\n"; 
		$path = reconstructRoute($scores,$currentKeyS);
		$path = smoothing($path,$scores);
		$path = superSmoothing($path,$scores);
		error_log("The meeting has been skipped, but the goal reached, and a path of ".count($path)." points has been created."); 
		return  array(true,$path);
	};
	//
	// пометим текущую точку как проверенную
	// Это даёт возможность избежать её от повторной проверки, что избавляет от зацикливания.
	$scores[$currentKeyS]['closedSet'] = true;	
	//

	// С конца
	asort($openSetG);	// сортировка по значению, сохраняет ключи и ставит указатель на первый элемент
	$currentKeyG = key($openSetG);	// ключ первого элемента
	array_shift($openSetG);	// удалим первый элемент очереди
	/*/ Встреча
	$sightCount ++;
	if(lineOfSight($currentKeyS,$currentKeyG,$scores)){
		//echo "Встреча достигнута с конца. currentKeyS=$currentKeyS; currentKeyG=$currentKeyG;\n";
		$routeS = reconstructRoute($scores,$currentKeyS);
		$routeG = reconstructRoute($scores,$currentKeyG);
		//echo "routeS "; print_r($routeS[0]); print_r($routeS[count($routeS)-1]);
		//echo "routeG "; print_r($routeG[0]); print_r($routeG[count($routeG)-1]);
		$path = array_merge($routeS, array_reverse($routeG));
		$path = smoothing($path,$scores);
		$path = superSmoothing($path,$scores);
		error_log("The meeting has been reached from goal, and a path of ".count($path)." points has been created."); 
		return  array(true,$path);
	};
	/*/
	//
	sscanf($currentKeyG, "%d:%d", $cx, $cy);
	if (($cx == $start['x']) and ($cy == $start['y'])) {
		//echo "Цель достигнута с конца, currentKey=$currentKeyG;\n"; 
		$path = reconstructRoute($scores,$currentKeyG);
		$path = smoothing($path,$scores);
		$path = superSmoothing($path,$scores);
		error_log("The meeting has been skipped, but the start reached, and a path of ".count($path)." points has been created."); 
		return  array(true,$path);
	};
	//
	// пометим текущую точку как проверенную
	// Это даёт возможность избежать её от повторной проверки, что избавляет от зацикливания.
	$scores[$currentKeyG]['closedSet'] = true;	
	//echo "[realFindRouteTheta] currentKeyS=$currentKeyS; ".count($openSetS).", currentKeyG=$currentKeyG; ".count($openSetG)."\n"; 
	
	// С начала - проверка окружения
	$distFromStart = distanceToPoint($currentKeyS, $keyG);
	if($distFromStart <= $maxSearchRadius) {	// Ограничение бесконечности: проверяем дистанцию от старта
		seeNeighbors($currentKeyS,$goal,$openSetS,$scores);
		if(empty($openSetS)) {
			error_log("The queue at the start has emptied, but the meeting point has not been reached.");
			break;
		};
	}; // Пропускаем узлы за пределами лимита
	
	// С конца - проверка окружения
	$distFromStart = distanceToPoint($currentKeyG, $keyS);
	if($distFromStart <= $maxSearchRadius) {	// Ограничение бесконечности: проверяем дистанцию от старта
		seeNeighbors($currentKeyG,$start,$openSetG,$scores);
		if(empty($openSetG)) {
			error_log("The queue at the goal has emptied, but the meeting point has not been reached.");
			break;
		};
	};	// Пропускаем узлы за пределами лимита
	
	// Встреча
	$sightCount ++;
	if(lineOfSight($currentKeyS,$currentKeyG,$scores)){
		//echo "Встреча достигнута. currentKeyS=$currentKeyS; currentKeyG=$currentKeyG;\n";
		$routeS = reconstructRoute($scores,$currentKeyS);
		$routeS = smoothing($routeS,$scores);	// запуск smoothing, а потом superSmoothing даёт тот же результат, что просто superSmoothing, но быстрее.
		$routeS = superSmoothing($routeS,$scores);	// нужно использовать для каждой половины отдельно, ибо оно собирает предков заново.
		$routeG = reconstructRoute($scores,$currentKeyG);
		$routeG = smoothing($routeG,$scores);
		$routeG = superSmoothing($routeG,$scores);
		//echo "routeS "; print_r($routeS[0]); print_r($routeS[count($routeS)-1]);
		//echo "routeG "; print_r($routeG[0]); print_r($routeG[count($routeG)-1]);
		$path = array_merge($routeS, array_reverse($routeG));
		$path = smoothing($path,$scores);	// для лечения стыка половин
		//$path = smoothing(array_reverse($path),$scores);	// Повторное сглаживание способно убрать лишние загогулины
		error_log("The meeting has been reached, and a path of ".count($path)." points has been created."); 
		return  array(true,$path);
	};
	//
} while(true);	// конец обработки очередей
// Возвращаем полученный путь вне зависимости, достигли мы конечной точки, или нет. Хотя бы одна точка там есть
$path = array_merge(reconstructRoute($scores,$currentKeyS), array_reverse(reconstructRoute($scores,$currentKeyG)));
$path = smoothing($path,$scores);
$path = superSmoothing($path,$scores);
return  array(false,$path);
}; // end function realFindRoute


function seeNeighbors($currentKey,$goal,&$openSet,&$scores){
global $realSafeCount,$safeCount;
// Окрестность точки, в которой будем вычислять. 8 направлений
// Вообще-то, нигде не сказано, что окрестность должна быть на расстоянии 1.
// Сказано, что точки окрестности должны быть видимы.
$neighbors = [[-1,-1],[0,-1],[1,-1],[-1,0],[1,0],[-1,1],[0,1],[1,1]];

sscanf($currentKey, "%d:%d", $cx, $cy);
foreach ($neighbors as $offset) {	// Для каждой точки, соседней с текущей
	//echo "[realFindRouteTheta] offset: ";print_r($offset);"\n";
	$nx = $cx + $offset[0];
	$ny = $cy + $offset[1];
	$neighborKey = "{$nx}:{$ny}";
	//echo "[realFindRouteTheta] neighborKey=$neighborKey;\n";
	
	// если точка в closed, то стоимость пути через неё уже известна и минимальна.
	if(@$scores[$neighborKey]['closedSet']) continue;	
	// точка не в closed, и ещё не проверялась
	if(!isset($openSet[$neighborKey])){
		$scores[$neighborKey]['gScore'] = INF;
		$scores[$neighborKey]['parent'] = NULL;
		$scores[$neighborKey]['closedSet'] = false;
	};
	
	//echo "[UpdateVertex] currentKey=$currentKey; neighborKey=$neighborKey;\n";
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
	// Path 1
	// Дистанция до точки окружения как дистанция до текущей точки + дистанция от текущей до точки окружения,
	// которая равна 1 или sqrt2
	$c = (($offset[0] != 0) and ($offset[1] != 0)) ? SQRT2 : 1.0;	// это расстояние в предположении, что соседняя точка рядом с текущей.
	//$c = distanceToPoint($neighborKey, $currentKey);	// это гораздо медленней
	$tentative_gScore = $scores[$currentKey]['gScore'] + $c;
	if($tentative_gScore < $scores[$neighborKey]['gScore']){
		$scores[$neighborKey]['parent'] = $currentKey;
		$scores[$neighborKey]['gScore'] = $tentative_gScore;

		$c = heuristic(array('x'=>$nx, 'y'=>$ny),$goal);
		$openSet[$neighborKey] = $scores[$neighborKey]['gScore'] + $c;
	};
};	// конец просмотра соседних точек
//unset($openSet);unset($scores);	// разорвём ссылку	
}; // end function seeNeighbors


?>
