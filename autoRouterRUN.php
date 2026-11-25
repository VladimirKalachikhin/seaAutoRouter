<?php
/* Обёртка для запуска seaAutoRouter веб-сервером.
Принимает в запросе параметр sourcegpx с именем файла gpx, запускает seaAutoRouter так, как это указано
в переменной webRUN params.php и возвращает результат запуска.

A wrapper for launching seaAutoRouter by a web server.
Accepts the "sourcegpx" parameter with the gpx file name in the request, and launches the seaAutoRouter 
as it specified in the webRUN variable of the params.php file, and returns the launch result.
*/
ob_start(); 	// попробуем перехватить любой вывод скрипта
/**/
ini_set('error_reporting', E_ALL & ~E_NOTICE & ~E_STRICT & ~E_DEPRECATED);
//ini_set('error_reporting', E_ALL & ~E_STRICT & ~E_DEPRECATED);
chdir(__DIR__); // задаем каталог выполнение скрипта
//require_once('fcommon.php');
require('params.php'); 	// пути и параметры
if(!@$systemOptions['phpCLIexec']) $systemOptions['phpCLIexec'] = trim(explode(' ',trim(shell_exec("ps -p ".(getmypid())." -o command=")))[0]);	// из PID системной командой получаем командную строку и берём первый отделённый пробелом элемент. Считаем, что он - команда запуска php. Должно работать и в busybox.
extract($systemOptions);	// 

$return = '';
if(!@$webRUN){
	$return = "ERROR: The AutoRouter is not configured.";
	goto OUTPUT;
};

$sourcegpx = filter_var(@$_REQUEST['sourcegpx'],FILTER_SANITIZE_STRING);
if(!$sourcegpx){
	$return = "ERROR: The sourcegpx is not specified.";
	goto OUTPUT;
};
$targetgpx = filter_var($_REQUEST['targetgpx'],FILTER_SANITIZE_STRING);
if(!$targetgpx){
	$name = pathinfo($sourcegpx, PATHINFO_FILENAME);
	$ext = pathinfo($sourcegpx, PATHINFO_EXTENSION);
	$targetgpx = pathinfo($sourcegpx, PATHINFO_DIRNAME).$name.'Auto.'.$ext;
};
//echo "sourcegpx=$sourcegpx; targetgpx=$targetgpx;<br>\n";

$execString = str_replace(array('{sourcegpx}','{php}','{targetgpx}'),array($sourcegpx,$phpCLIexec,$targetgpx),$webRUN);
$execString  = $execString . ' &';	// не ждать
//error_log("autoRouteRUN.php Маршрут создаётся запуском:$execString;");
//echo "autoRouteRUN.php Маршрут создаётся запуском:$execString;<br>\n";
$ret = exec($execString,$output,$result_code);
//echo "ret=$ret;<br>\n";
echo "result_code=$result_code;<br>\n";
//echo "output:<pre>";print_r($output); echo"</pre><br>\n"; exit;
if($result_code){
	$return = "ERROR: The AutoRouter failed to launch.";
	goto OUTPUT;
};
$return = implode("\n",$output);

OUTPUT:
ob_end_clean(); 			// очистим, если что попало в буфер
//header('Content-Type: application/json;charset=utf-8;');
echo "$return\n";

?>
