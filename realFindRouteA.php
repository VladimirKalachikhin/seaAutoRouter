<?php
/**/
function realFindRoute($start,$goal,$maxSearchRadius = 1024){
/* Поиск пути алгоритмом A* 

Вопреки ожиданиям, отложенная проверка допустимости замедляет поиск более чем в четыре раза.
*/
global $realSightCount,$sightCount; // FOR TEST
global $realSafeCount,$safeCount;	// FOR TEST
error_log("Calculating the route between two points using the A* algorithm with smoothing");
// Считается, что начальная и конечная точки былы проверены заранее
//if (!isNodeSafe($start['x'],$start['y']) or !isNodeSafe($goal['x'],$goal['y'])) {
//	return false;
//};
// узлы, требующие просмотра. Очередь с приоритетом.
// Вокруг этой очереди - все пляски. pointKey => f(point)
// Кроме того, её нужно быстро сортировать по значению.
// f(x) = g(x) + h(x), стоимость пути от начальной точки плюс эвристика.
// f(x), ожидаемая полная стоимость пути через точку
$openSet = array();	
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
// Окрестность точки, в которой будем вычислять. 8 направлений
$neighbors = [[-1,-1],[0,-1],[1,-1],[-1,0],[1,0],[-1,1],[0,1],[1,1]];

// Заносим начальную точку
$currentKey = "{$start['x']}:{$start['y']}";
$scores[$currentKey] = array();
$scores[$currentKey]['gScore'] = 0;
$scores[$currentKey]['parent'] = $currentKey;	// у начальной точки предок - она сама. Тогда у каждой точки всегда есть предок, и не надо проверять.

$openSet[$currentKey] = $scores[$currentKey]['gScore'] + heuristic($start,$goal);	// 

while (!empty($openSet)) {
	asort($openSet);	// сортировка по значению, сохраняет ключи и ставит указатель на первый элемент
	$currentKey = key($openSet);	// ключ первого элемента
	array_shift($openSet);	// удалим первый элемент очереди
	sscanf($currentKey, "%d:%d", $cx, $cy);	// эта штука радикально быстрей explode
	
	// пометим текущую точку как проверенную
	// Это даёт возможность избежать её от повторной проверки, что избавляет от зацикливания.
	$scores[$currentKey]['closedSet'] = true;	

	/*/ SetVertex: Lazy, реализация отложенной проверки допустимости
	$safeCount ++;
	if(!isset($scores[$currentKey]['nodeSafe'])) {
		$scores[$currentKey]['nodeSafe'] = IsNodeSafe($cx, $cy);
	};
	if(!$scores[$currentKey]['nodeSafe']) continue;	// исключаем точку окружения и из дальнейшей проверки, и из кандидатов на точку пути
	/*/	
	// Достигли цели
	if (($cx == $goal['x']) and ($cy == $goal['y'])) {
		$path = reconstructRoute($scores,$currentKey);
		$path = smoothing($path,$scores);
		$path = superSmoothing($path,$scores);	// оно, конечно, ещё сглаживает, но долго...
		error_log("The goal has been reached,  and a path of ".count($path)." points has been created.");
		return array(true,$path);
	};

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
		if(!@$openSet[$neighborKey]){
			$scores[$neighborKey]['gScore'] = INF;
			$scores[$neighborKey]['parent'] = NULL;
		};
		
		// проверка допустимости точки откладывается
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
		$tentative_gScore = $scores[$currentKey]['gScore'] + distanceToPoint($currentKey, $neighborKey);
		if($tentative_gScore < $scores[$neighborKey]['gScore']){
			// Theta: назначаем предком не текущую точку, а её предка.
			// Фактически, это просто сглаживание ломаной, полученной алгоритмом A*.
			// При этом, мы не проверяем видимости этого предка, оставляя это на потом: Lazy
			$scores[$neighborKey]['parent'] = $currentKey;
			$scores[$neighborKey]['gScore'] = $tentative_gScore;
			// этого нет в статье, но если у узла уже есть gScore, то он "расширенный", а значит,
			// находится в closedSet
			// Однако, удаление из closed ничего не меняет? Количество проверок допустимости
			// остаётся прежним. А оно и так не в closed, ибо проверка выше
			//$scores[$neighborKey]['closedSet'] = false;	

			$openSet[$neighborKey] = $scores[$neighborKey]['gScore'] + heuristic(array('x'=>$nx, 'y'=>$ny),$goal);

		};
	};	// конец просмотра соседних точек
};	// конец обработки очереди
error_log("Очередь опустела, но конечная точка не была достигнута");
// Возвращаем полученный путь вне зависимости, достигли мы конечной точки, или нет. Хотя бы одна точка там есть
$path = reconstructRoute($scores,$currentKey);
$path = smoothing($path,$scores);
return array(false,$path);	// если очередь опустела, а конечная точка не была достигнута
}; // end function realFindRouteTheta


?>
