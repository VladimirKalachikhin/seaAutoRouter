[По-русски](README.ru-RU.md)  
# seaAutoRouter [![License: CC BY-NC-SA 4.0](Cc-by-nc-sa_icon.svg)](https://creativecommons.org/licenses/by-nc-sa/4.0/deed.en)
An application for automatically plotting a vessel’s route across any water area, taking into account the draft, height, and the desired distance from obstacles. 
The route being plotted follows the shipping lane and the local conditions where possible and necessary, but does not, on the whole, comply with the requirements of the navigation regulations.  
Designed for route planning in recreational boating.  
The application accepts input data in gpx format with a route in the form of a list of points required to be visited and returns data in gpx format with a safe route between the specified points. It can be launched from the command line, and the latest versions of the [GaladrielMap](https://github.com/VladimirKalachikhin/Galadriel-map) cartographer have a full‑fledged graphical interface.
![auto route](screenshots/s0.jpeg)
**No information provided or not provided by this application can be the basis for any action or omission of the skipper.**  
And, of course, the author accepts no liability whatsoever.

The application code has been written without the use of cybernetic entities, ‘best practices’, OOP or IDE.

## v. 0.1
To build the route, the user-specified depth chart in [Digital Elevation Model (DEM)](https://www.mdpi.com/2072-4292/13/18/3581) format and a navigational vector chart in [mvt](https://mapbox.github.io/vector-tile-spec/) format are used, with feature names in accordance with the [IHO S-57 Transfer Standard for Digital Hydrographic Data](https://iho.int/en/standards-and-specifications). Unfortunately, we know of very few such maps, but two of them are listed in the default configuration file. Admittedly, they only cover the Scandinavian waters of the Baltic Sea, so mariners from other regions will have to find their own sources of information.  
The app does not guarantee that it will calculate the shortest route, but the route it finds will be close to the shortest. If you need to find the shortest possible route, you can specify the relevant algorithm.  
It is worth bearing in mind that calculating a route on an arbitrary map is a very resource-intensive task, so when using the app, you will need a powerful computer and a fair bit of patience. A processor with a large number of computing cores provides an advantage, because the application is designed with significant execution parallelism: each pair of points of each source route is calculated by a separate process.  
The main purpose is to create an output file in GPX format. Depending on the source file, the output file contains one or more routes (**rte**), and navigation devices that support the GPX format can use them: to display them on screen or to follow them.


## Features
* The route is created based on the user's requirements: safe depth, vertical clearance, and acceptable distance to obstacles.
* Data sources are specified by the user.
* The map data prepared for route planning is stored locally (direct or by [GaladrielCache](https://github.com/VladimirKalachikhin/Galadriel-cache )) and reused to build other routes in the same region.
* It is possible to use a different route-planning algorithm. The app includes several traditional algorithms.
* The parameters for calculating the route can be specified directly in the source gpx file.
* The application can be run both from the command line and from a web server, for which there is a special wrapper with flexible features.
* A web server built into PHP can be used as a web server.


## Restrictions
Remember that any maps are just maps, and in general, they have nothing to do with reality.


## Requirements
Linux, GDAL>=3.7, PHP>=7.4 You pay with performance for the fact that this works in PHP 8.


## Installation
Just copy the files.


## Configuration
Everything you need to configure the application is contained in the well-documented configuration file `params.php`. This file contains code in PHP, so following the language rules is mandatory.  
The parameters in the file are divided into two parts: *defaultOptions* and *systemOptions*. Based on the first part, the name of the directory for storing the data prepared for route calculation is determined, so that a separate dataset is created for each combination of user parameters. This storage does not require any maintenance, and the data can be deleted at any time: if necessary, it will be created again.  
It is assumed that the application receives maps not directly from the Internet, but through local storage, for example, [GaladrielCache](https://github.com/VladimirKalachikhin/Galadriel-cache ) or another caching proxy. Therefore, the application does not have any means to overcome the difficulties of the modern Internet, and relies on a proxy for this.  
The desired level of detail also has a significant impact on the time taken to obtain the result. By default, the level of detail (the *DEMzoom* parameter) corresponds to a scale of 12 (approximately 10 metres per on-screen map pixel at mid-latitudes), which is equivalent to the typical level of detail found on paper maps and the accuracy of a consumer-grade satellite positioning receiver. However, in many cases, it is possible to reduce the level of detail to scale 11, which will result in a significant increase in the speed of route calculation.  


## Usage
### From command line
```
cat source.gpx | php seaAutoRouter.php > target.gpx
```
Error messages are output to stderr.  
Return codes:  
* 0
* 1	unknown error
* 2	not well-formed gpx
* 4	no rte found in gpx
* 10	route not found

### Via a web server
To run the application via a web server, there is a wrapper script called `autoRouterRUN.php`. Exactly how it calls `seaAutoRouter.php` is specified in the configuration via the *webRUN* variable.  
The wrapper accepts an HTTP request with two parameters: **sourcegpx** and **targetgpx**, the values of which replace the placeholders {sourcegpx} and {targetgpx} in the *webRUN* variable, respectively. The last parameter is optional; if omitted, its value will be the same as that of the first parameter with ‘Auto’ at the end of its name. It is assumed that both parameters are file names.

You do not need a full-fledged web server to call the wrapper; the web server built into the PHP environment is perfectly adequate. To run it, go to the directory containing the application and execute the following:
```
php -S 0.0.0.0:8080 phphttpcredentials.php
```
where  
0.0.0.0 means accepting requests from all network addresses of the computer.,  
8080 – the port that will be handled by the server (any port above 1024 that is available, so that root privileges are not required).  
The `phphttpcredentials.php` file is required if `autoRouterRUN.php` is not located on the same machine as the page from which the request to `autoRouterRUN.php` was made. In other words, you want to run seaAutoRouter on a different machine from the one hosting your website. The `phphttpcredentials.php` file sends the browser the headers of the idiotic CORS protocol, without which the browser won’t allow a request to a host other than the one from which the page was loaded.

Running `autoRouterRUN.php` via a full-fledged web server is organised in the usual way.


### Building a route between two points
The app’s core function – plotting a route between two points – can be accessed separately:
```
php findRoute.php --from='json|base64' --to='json|base64' --options='json|base64' --algorithm=filename.php
```
A json string containing an array of route points from '--from' to '--to' will be returned.  
The parameters are as follows:  
--from, --to - geographical coordinates of the start and end points in decimal form as a json string {"lat":"xx.xx","lon":"xx.xx"}.  
--options - any parameters from `params.php ` as a json string in the format {"key":value}  
The json string must be a valid json string, i.e., following the json syntax is mandatory. In addition, json strings <u>must</u> be enclosed in <u>single</u> quotation marks.  
Instead of json strings, you can use their base64 representation, which eliminates problems with quotation marks and other special characters. The base64 string does not need to be enclosed in any quotes.  
--algorithm — the name of the file containing the function that implements a particular route‑building algorithm. The following algorithms are available:
* `realFindRouteDoubleA.php` - default algorithm. An author's modification of the A\* algorithm, followed by smoothing, which gives arbitrary directions of movement. The algorithm does not guarantee finding the shortest path, but it gives a path close to the shortest one. This is the fastest algorithm.
* `realFindRouteA.php` - the classic A\* algorithm, followed by smoothing. Guarantees that the shortest route will be found.
* `realFindRouteLazyTheta.php` - algorithm LazyTheta. A well-known modification of the A\* algorithm, which has all the properties of A\*, plus it gives an arbitrary direction of movement. It can create a route following the coastline. The slowest algorithm.

The result of building a route as a json string is output to stdout. The json string contains an array of waypoints for the calculated route in the same format as the ‘--from’ and ‘--to’ points.  
Error messages are output to stderr.  
In addition, the following return codes are used:
* 0
* 1	unknown error
* 3	not well-formed json
* 5	couldn't get the DEM file
* 6	couldn't get the vmt file
* 7	couldn't get the pseudo DEM file
* 10	route not found
* 20	already run

For example, the command:
```
php findRoute.php --from='{"lat":"59.36172","lon":"18.26683"}' --to='{"lat":"59.430411","lon":"18.381844"}' --options='{"DEMzoom":12,"safetyRadius":50,"shallowDepth":5,"verticalClearance":13}' --algorithm=realFindRouteDoubleA.php
```
returns the route in the title image.

Of course, `findRoute.php `it can also be run by a web server through a wrapper `autoRouterRUN.php `as described above.

### Specifying parameters in the gpx file
Any route building parameters from the configuration file `params.php ` can be specified directly in the gpx source file. These parameters will be used to build a route based on the points in this file.  
The parameters must be specified inside the \<desc\> field of the \<metadata\> block as a JSON string of the form {"key":value}. Following the json syntax is mandatory. Simple text in the same field is acceptable.  
However, inside xml, which is gpx, many characters (at least & < >) are invalid, and in the json string must be replaced with their html representations (\&amp; \&lt; \&gt;)


## Support
[Forum](https://github.com/VladimirKalachikhin/Galadriel-map/discussions)


