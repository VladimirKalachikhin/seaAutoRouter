<?php
/**/
function realFindRoute($start,$goal,$maxSearchRadius = 1024){
/* Поиск пути алгоритмом Lazy Theta */
global $realSightCount,$sightCount; 
global $realSafeCount,$safeCount;
error_log("Calculating the route between two points using the Lazy Theta* algorithm.");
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
	
	// SetVertex: Lazy, реализация отложенной проверки видимости
	$parentKey = $scores[$currentKey]['parent'];	// он всегда есть
	//echo "currentKey=$currentKey; parentKey=$parentKey;\n";
	$sightCount ++;
	if(!lineOfSight($parentKey,$currentKey,$scores)){	// проверим видимость
		//echo "Видимости нет из parent $parentKey в current $currentKey\n";
		// Ищем лучшего соседа среди уже обработанных узлов.
	    $bestParentKey = null;
	    $bestG = INF;
		foreach ($neighbors as $offset) {	// Для каждой точки, соседней с текущей
			$nx = $cx + $offset[0];
			$ny = $cy + $offset[1];
			$neighborKey = "{$nx}:{$ny}";
			if(@$scores[$neighborKey]['closedSet']){	// точка окружения в closed и уже проверялась
				//$c = (($offset[0] != 0) and ($offset[1] != 0)) ? SQRT2 : 1.0;	// это расстояние в предположении, что соседняя точка рядом с текущей.
				$c = distanceToPoint($neighborKey, $currentKey);
			    $tentative_gScore = $scores[$neighborKey]['gScore'] + $c;
			    if($tentative_gScore < $bestG){
		            $bestG = $tentative_gScore;
		            $bestParentKey = $neighborKey;
			    };
			};
		};
		// В окружении текущей точки имеется по крайней мере одна точки из closed
		$scores[$currentKey]['gScore'] = $bestG;
		$scores[$currentKey]['parent'] = $bestParentKey;
		$parentKey = $scores[$currentKey]['parent'];
		//echo "Новый parent $parentKey\n";
		// В результате gScore у нас новая, но текущая точка всё равно лучшая из имеющихся?
		// По идее, её надо вернуть в open и повторить выбор.
		// Да, она лучшая, потому что мы и ищем лучшую в foreach.
	};
	
	// Достигли цели
	if (($cx == $goal['x']) and ($cy == $goal['y'])) {
		$path = reconstructRoute($scores,$currentKey);
		error_log("The goal has been achieved, and a path of ".count($path)." points has been created.");
		return array(true,$path);
	};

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
		if(!@$openSet[$neighborKey]){
			$scores[$neighborKey]['gScore'] = INF;
			$scores[$neighborKey]['parent'] = NULL;
		};
		
		//echo "[UpdateVertex] currentKey=$currentKey; neighborKey=$neighborKey;\n";
		// Проверка допустимости
		// В tilesCache кешируется обстоятельство проходимости точки на карте как таковой, 
		// т.е., наличие или отсутствие препятствия.
		// В scores - обстоятельство допустимости точки маршрута, т.е., с учётом расстояния до препятствия.
		// Несмотря на то, что здесь проверяются на допустимость все восемь точек, и, казалось бы,
		// выгоднее отложить эту проверку, и выполнять её в SetVertex перед проверкой видимости,
		// на практике с проверкой здесь работает в два раза быстрее, чем с проверкой там.
		// Я не вполне понимаю, почему, но, возможно, потому, что при проверке здесь больше запрещённых
		// точек сразу изываются из дальнейшего рассмотрения. Подтверждением может служить то, что
		// просто Theta вычисляет другой путь, если проверять допустимость отложено. Lazy Theta - 
		// вроде, такой же.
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
		//echo "ComputeCost parentKey=$parentKey;\n";
		// Path 2 Считаем, что видимость от предка текущей точки к точке окружения есть
		// Дистанция до точки окружения как дистанция до предка текущей точки + 
		// дистанция от предка текущей до точки окружения по прямой.
		$tentative_gScore = $scores[$parentKey]['gScore'] + distanceToPoint($parentKey, $neighborKey);
		if($tentative_gScore < $scores[$neighborKey]['gScore']){
			// Theta: назначаем предком не текущую точку, а её предка.
			// Фактически, это просто сглаживание ломаной, полученной алгоритмом A*.
			// При этом, мы не проверяем видимости этого предка, оставляя это на потом: Lazy
			$scores[$neighborKey]['parent'] = $parentKey;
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
error_log("The queue was empty, but the end point was not reached.");
// Возвращаем полученный путь вне зависимости, достигли мы конечной точки, или нет. Хотя бы одна точка там есть
return array(false,reconstructRoute($scores,$currentKey));	// если очередь опустела, а конечная точка не была достигнута
}; // end function realFindRouteTheta


?>
