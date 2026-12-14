<?php
/**
 * Verificación del tema RAU.
 *
 * Uso:   php bin/verificar.php
 * Salida: 0 si todo pasa, 1 si hay algún fallo.
 *
 * Cada comprobación de aquí corresponde a un fallo REAL que estuvo en producción sin que nadie
 * lo notara. No son buenas prácticas genéricas: son las trampas concretas en las que ya cayó
 * este tema, escritas para que no vuelvan a entrar sin avisar.
 *
 * Los cuatro patrones que produjeron casi todos los errores encontrados:
 *   1. Datos o fórmulas duplicados que con el tiempo divergen (grid squares, Haversine, Morse,
 *      prefijos, concursos, fase lunar, potencias del decreto).
 *   2. Ausencia de dato tratada como dato: parseInt(x)||0 convertía "sin lectura" en cero, y el
 *      panel anunciaba "condiciones excelentes" cuando la fuente no había dicho nada.
 *   3. Símbolos compartidos declarados con const a media altura del archivo, después de que
 *      algún consumidor los use. Aborta el script entero y deja media página sin inicializar.
 *   4. Números escritos a mano que se desfasan del dato real (el catálogo se quedó en 53).
 */

// Solo desde la línea de comandos. Está dentro del tema, así que el servidor web también lo
// ejecutaba: cualquiera que pidiera /wp-content/themes/rau-theme/bin/verificar.php lo ponía a
// correr (35 procesos php -l y otros tantos node --check por petición), sin límite.
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 404 );
	exit;
}

$raiz = dirname( __DIR__ );
$fallos = 0;
$avisos = 0;

function titulo( $t ) { echo "\n\033[1m" . $t . "\033[0m\n" . str_repeat( '-', 72 ) . "\n"; }
function ok( $m )    { echo "  \033[32mOK\033[0m    " . $m . "\n"; }
function mal( $m )   { global $fallos; $fallos++; echo "  \033[31mFALLA\033[0m " . $m . "\n"; }
function aviso( $m ) { global $avisos; $avisos++; echo "  \033[33mAVISO\033[0m " . $m . "\n"; }

$php_files = array_merge( glob( "$raiz/*.php" ), glob( "$raiz/inc/*.php" ) );
$js   = file_get_contents( "$raiz/inc/herramientas-scripts.php" );
// Versión sin comentarios: si no, los ejemplos escritos DENTRO de un comentario se detectan
// como código real. Le pasó a este mismo guion en su primera ejecución.
$js_sin_comentarios = preg_replace( array( '#/\*.*?\*/#s', '#(?<!:)//[^\n]*#' ), '', $js );
$html = file_get_contents( "$raiz/page-herramientas.php" );
$fn   = file_get_contents( "$raiz/functions.php" );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '1. Sintaxis PHP' );
$malos = array();
foreach ( $php_files as $f ) {
	exec( 'php -l ' . escapeshellarg( $f ) . ' 2>&1', $out, $rc );
	if ( 0 !== $rc ) $malos[] = basename( $f );
	$out = array();
}
$malos ? mal( 'con errores de sintaxis: ' . implode( ', ', $malos ) )
       : ok( count( $php_files ) . ' archivos PHP validan' );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '2. Versión coherente entre functions.php y style.css' );
preg_match( "/RAU_THEME_VERSION', '([^']+)'/", $fn, $v1 );
preg_match( '/^Version:\s*(.+)$/m', file_get_contents( "$raiz/style.css" ), $v2 );
$a = $v1[1] ?? '?'; $b = trim( $v2[1] ?? '?' );
$a === $b ? ok( "ambas en $a" ) : mal( "functions.php dice $a y style.css dice $b" );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '3. Herramientas registradas ↔ paneles del HTML' );
preg_match( '/function rau_get_herramientas_tabs\(\) \{(.*?)\n\}/s', $fn, $m );
preg_match_all( "/'id'=>'([a-z0-9]+)'/", $m[1] ?? '', $ids );
$tabs = $ids[1] ?? array();
preg_match_all( '/id="panel-([a-z0-9]+)"/', $html, $p );
$paneles = array_unique( $p[1] );
$sin_panel = array_diff( $tabs, $paneles );
$sin_tab   = array_diff( $paneles, $tabs );
if ( $sin_panel ) mal( 'herramientas sin panel: ' . implode( ', ', $sin_panel ) );
if ( $sin_tab )   mal( 'paneles sin herramienta registrada: ' . implode( ', ', $sin_tab ) );
if ( ! $sin_panel && ! $sin_tab ) ok( count( $tabs ) . ' herramientas, todas con su panel' );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '3b. Integridad de los grupos de herramientas' );
// Una herramienta puede 'incluir' a otras para no ocupar entradas separadas en el catálogo. Si un
// id incluido no existe, o existe pero no está marcado 'oculta', la herramienta desaparece del
// catálogo sin aparecer en ningún grupo: inalcanzable salvo por su URL directa.
// Se recorre línea a línea: cada herramienta ocupa una. Un regex que pare en el primer ']' se
// corta DENTRO del array 'incluye' y no ve ninguna inclusión — le pasó a este mismo guion.
$entradas = array();
foreach ( explode( "\n", $m[1] ?? '' ) as $linea ) {
	if ( preg_match( "/'id'=>'([a-z0-9]+)'/", $linea, $id ) ) $entradas[] = array( $linea, $id[1], $linea );
}
$todas = array(); $ocultas = array(); $incluidas = array();
foreach ( $entradas as $e ) {
	$todas[ $e[1] ] = true;
	// 'redirige' marca una herramienta retirada cuya URL lleva a otro lugar (p. ej. el Dashboard,
	// que quedó dentro del centro de mando): está oculta a propósito y no necesita grupo.
	if ( strpos( $e[2], "'oculta'=>true" ) !== false && strpos( $e[2], "'redirige'=>" ) === false ) $ocultas[ $e[1] ] = true;
	if ( preg_match( "/'incluye'=>\[([^\]]*)\]/", $e[2], $inc ) ) {
		foreach ( preg_split( "/\s*,\s*/", trim( $inc[1] ) ) as $x ) {
			$x = trim( $x, "' " );
			if ( '' !== $x ) $incluidas[ $x ] = $e[1];
		}
	}
}
$errores = array();
foreach ( $incluidas as $sub => $lider ) {
	if ( ! isset( $todas[ $sub ] ) )   $errores[] = "$lider incluye '$sub', que no existe";
	elseif ( ! isset( $ocultas[ $sub ] ) ) $errores[] = "'$sub' está en un grupo pero no marcada 'oculta' (saldría dos veces)";
}
foreach ( array_keys( $ocultas ) as $o ) {
	if ( ! isset( $incluidas[ $o ] ) ) $errores[] = "'$o' está oculta pero ningún grupo la incluye: quedaría inalcanzable";
}
$errores ? mal( implode( '; ', $errores ) )
         : ok( count( $incluidas ) . ' herramientas agrupadas, todas alcanzables desde su grupo' );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '4. Contadores calculados, no escritos a mano' );
// El botón del catálogo se quedó en "53" al añadir una herramienta.
if ( preg_match( '/Catálogo \((\d+)\)/u', $html, $c ) ) {
	mal( "el contador del catálogo está fijo en {$c[1]}; debe salir de count( rau_get_herramientas_tabs() )" );
} else {
	ok( 'el contador del catálogo se calcula' );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '5. Símbolos compartidos declarados antes de usarse' );
// Un const usado antes de su línea lanza ReferenceError y aborta TODO el script: los módulos
// definidos más abajo nunca se inicializan y sus paneles quedan en "Cargando…" para siempre.
foreach ( array( 'MORSE', 'PFX_GEO', 'PFX' ) as $sym ) {
	if ( ! preg_match( '/^const ' . $sym . '\s*=/m', $js, $d, PREG_OFFSET_CAPTURE ) ) {
		aviso( "no encuentro la declaración de $sym" );
		continue;
	}
	$pos_decl = $d[0][1];
	$primer_uso = null;
	foreach ( array( '/\b' . $sym . '\s*\[/', '/=\s*' . $sym . '\s*[;,)]/' ) as $pat ) {
		if ( preg_match( $pat, $js, $u, PREG_OFFSET_CAPTURE ) ) {
			if ( null === $primer_uso || $u[0][1] < $primer_uso ) $primer_uso = $u[0][1];
		}
	}
	if ( null !== $primer_uso && $primer_uso < $pos_decl ) {
		$ln = substr_count( substr( $js, 0, $primer_uso ), "\n" ) + 1;
		mal( "$sym se usa en la línea $ln, antes de declararse" );
	} else {
		ok( "$sym se declara antes de cualquier uso" );
	}
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '6. Acceso al DOM sin protección a nivel superior' );
// document.getElementById('x').addEventListener(...) suelto: si el id no existe, TypeError y
// muere el resto del script. Debe usarse rauOn(), que avisa por consola y sigue.
$n = preg_match_all( '/^document\.getElementById\(/m', $js_sin_comentarios );
$n ? mal( "$n llamada(s) sueltas; usa rauOn( id, evento, fn )" )
   : ok( 'ninguna; todas pasan por rauOn()' );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '7. Ids que el JS busca y no existen en el HTML' );
preg_match_all( "/getElementById\('([^']+)'\)/", $js_sin_comentarios, $g );
preg_match_all( '/id="([^"<>]+)"/', $html, $h );
$en_html = array_flip( $h[1] );
$huerfanos = array();
foreach ( array_unique( $g[1] ) as $id ) {
	if ( isset( $en_html[ $id ] ) ) continue;
	// Encadenar propiedades sobre un id inexistente es lo peligroso; guardarlo en variable no.
	if ( preg_match( "/getElementById\('" . preg_quote( $id, '/' ) . "'\)\s*\./", $js_sin_comentarios ) ) {
		$huerfanos[] = $id;
	}
}
$huerfanos ? mal( 'acceso encadenado a ids inexistentes: ' . implode( ', ', $huerfanos ) )
           : ok( 'ningún acceso encadenado a un id que no exista' );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '8. Integridad de la tabla de prefijos' );
if ( preg_match( '/const PFX_GEO=\{(.*?)\n\};/s', $js, $t ) ) {
	preg_match_all( "/'([A-Z0-9]+)':'([^']*)'/", $t[1], $e, PREG_SET_ORDER );
	$claves = array(); $mal_formato = array(); $mal_coord = array(); $dup = array();
	foreach ( $e as $x ) {
		if ( isset( $claves[ $x[1] ] ) ) $dup[] = $x[1];
		$claves[ $x[1] ] = true;
		$campos = explode( '|', $x[2] );
		if ( 6 !== count( $campos ) ) { $mal_formato[] = $x[1]; continue; }
		$lat = (float) $campos[4]; $lng = (float) $campos[5];
		if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) $mal_coord[] = $x[1];
	}
	if ( $dup )         mal( 'claves duplicadas: ' . implode( ', ', array_unique( $dup ) ) );
	if ( $mal_formato ) mal( 'sin los 6 campos: ' . implode( ', ', $mal_formato ) );
	if ( $mal_coord )   mal( 'coordenadas fuera de rango: ' . implode( ', ', $mal_coord ) );
	if ( ! $dup && ! $mal_formato && ! $mal_coord ) ok( count( $e ) . ' prefijos, sin duplicados y con coordenadas válidas' );
} else {
	aviso( 'no encuentro PFX_GEO' );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '9. Tabla Morse contra ITU-R M.1677-1' );
$ITU = array(
	'A'=>'.-','B'=>'-...','C'=>'-.-.','D'=>'-..','E'=>'.','F'=>'..-.','G'=>'--.','H'=>'....',
	'I'=>'..','J'=>'.---','K'=>'-.-','L'=>'.-..','M'=>'--','N'=>'-.','O'=>'---','P'=>'.--.',
	'Q'=>'--.-','R'=>'.-.','S'=>'...','T'=>'-','U'=>'..-','V'=>'...-','W'=>'.--','X'=>'-..-',
	'Y'=>'-.--','Z'=>'--..','0'=>'-----','1'=>'.----','2'=>'..---','3'=>'...--','4'=>'....-',
	'5'=>'.....','6'=>'-....','7'=>'--...','8'=>'---..','9'=>'----.','/'=>'-..-.',
);
if ( preg_match( '/const MORSE=\{(.*?)\n\};/s', $js, $t ) ) {
	preg_match_all( "/'?([A-Z0-9\/])'?\s*:\s*'([^']*)'/", $t[1], $e, PREG_SET_ORDER );
	$tabla = array(); foreach ( $e as $x ) $tabla[ $x[1] ] = $x[2];
	$errores = array(); $faltan = array();
	foreach ( $ITU as $k => $v ) {
		if ( ! isset( $tabla[ $k ] ) ) { $faltan[] = $k; continue; }
		if ( $tabla[ $k ] !== $v ) $errores[] = "$k es '{$tabla[$k]}' y debería ser '$v'";
	}
	if ( $errores ) mal( implode( '; ', $errores ) );
	// La barra importa: aparece en todo indicativo portátil (HK4RAU/P)
	if ( $faltan ) mal( 'caracteres ausentes: ' . implode( ' ', $faltan ) );
	if ( ! $errores && ! $faltan ) ok( 'las 37 letras, cifras y la barra coinciden con la norma' );
} else {
	aviso( 'no encuentro la tabla MORSE' );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '10. Fórmulas y datos duplicados' );
// Bloques de 4+ líneas repetidos textualmente. Así divergieron los grid squares (124 km de
// error), la fórmula de Yagi y la tabla Morse, sin que nadie lo notara.
$lineas = array();
foreach ( array( 'functions.php', 'front-page.php', 'page-herramientas.php', 'inc/herramientas-scripts.php' ) as $rel ) {
	$n = 0;
	foreach ( explode( "\n", file_get_contents( "$raiz/$rel" ) ) as $l ) {
		$n++;
		$t = trim( preg_replace( '/\s+/', ' ', $l ) );
		if ( strlen( $t ) < 30 ) continue;
		if ( preg_match( '#^(//|/\*|\*|<!--)#', $t ) ) continue;
		$lineas[] = array( $rel, $n, $t );
	}
}
$bloques = array();
for ( $i = 0; $i + 3 < count( $lineas ); $i++ ) {
	if ( $lineas[$i][0] !== $lineas[$i+3][0] ) continue;
	if ( $lineas[$i+3][1] - $lineas[$i][1] !== 3 ) continue;
	$clave = $lineas[$i][2] . "\n" . $lineas[$i+1][2] . "\n" . $lineas[$i+2][2] . "\n" . $lineas[$i+3][2];
	$bloques[ md5( $clave ) ][] = $lineas[$i][0] . ':' . $lineas[$i][1];
}
$reps = array();
foreach ( $bloques as $ub ) if ( count( $ub ) > 1 ) $reps[] = implode( ' y ', $ub );
if ( count( $reps ) > 8 ) {
	aviso( count( $reps ) . ' bloques de 4+ líneas repetidos — revisa si alguno es un dato o una fórmula' );
	foreach ( array_slice( $reps, 0, 5 ) as $r ) echo "          $r\n";
} else {
	ok( count( $reps ) . ' bloques repetidos (solapamientos triviales, por debajo del umbral)' );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '11. Ausencia de dato tratada como dato' );
// parseInt(x)||0 convierte "la fuente no reportó nada" o "el campo está vacío" en cero. En el panel
// de propagación eso anunciaba un índice K ausente como "condiciones excelentes para HF"; en la
// autonomía de batería, un consumo borrado contaba como 0 mA e inflaba las horas.
// Cada uso tiene que declarar en la misma línea que el cero es legítimo: /* 0 legítimo: motivo */.
// La primera versión de esta comprobación usaba \([^)]*\) y no veía getElementById('x').value
// por el paréntesis anidado: contaba 13 de 31.
$sin_justificar = array();
$justificados = 0;
foreach ( array_merge( $php_files, glob( "$raiz/assets/*.js" ) ) as $f ) {
	foreach ( file( $f ) as $i => $linea ) {
		$t = ltrim( $linea );
		if ( strpos( $t, '//' ) === 0 || strpos( $t, '*' ) === 0 ) continue; // comentario
		if ( ! preg_match( '/parse(?:Int|Float)\((?:[^()]|\([^()]*\))*\)\s*\|\|\s*0(?![.\d])/', $linea ) ) continue;
		if ( strpos( $linea, '0 legítimo' ) !== false ) { $justificados++; continue; }
		$sin_justificar[] = basename( $f ) . ':' . ( $i + 1 ) . '  ' . trim( substr( $t, 0, 90 ) );
	}
}
if ( $sin_justificar ) {
	mal( count( $sin_justificar ) . " uso(s) de parseInt/parseFloat(...)||0 sin justificar. Si el cero es un valor real, márcalo con /* 0 legítimo: motivo */; si no, trata el NaN y muestra '—'" );
	foreach ( $sin_justificar as $x ) echo "          $x\n";
} else {
	ok( "ningún ||0 sin justificar ($justificados marcados como cero legítimo)" );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '12. Endpoints que escriben en la base de datos' );
// Todo endpoint público que escribe debe tener límite por IP; si no, cualquiera puede inundarlo.
preg_match_all( '/function (rau_[a-z_0-9]+)\s*\(\s*\)\s*\{(.*?)\n\}/s', $fn, $fns, PREG_SET_ORDER );
$sin_limite = array();
foreach ( $fns as $f ) {
	$cuerpo = $f[2];
	$escribe = preg_match( '/\b(wp_insert_post|update_option|update_post_meta|wp_insert_comment)\s*\(/', $cuerpo );
	if ( ! $escribe ) continue;
	// Solo interesan los que están expuestos a visitantes anónimos. Las tareas de cron y las
	// funciones internas escriben también, pero no las puede invocar cualquiera desde fuera.
	if ( ! preg_match( "/add_action\(\s*'wp_ajax_nopriv_[a-z_0-9]+',\s*'" . preg_quote( $f[1], '/' ) . "'\s*\)/", $fn ) ) continue;
	$protegido = strpos( $cuerpo, 'get_transient' ) !== false
	          || strpos( $cuerpo, 'wp_verify_nonce' ) !== false
	          || strpos( $cuerpo, 'current_user_can' ) !== false;
	if ( ! $protegido ) $sin_limite[] = $f[1];
}
$sin_limite ? mal( 'escriben sin nonce, capability ni límite por IP: ' . implode( ', ', $sin_limite ) )
            : ok( 'todos los que escriben tienen nonce, capability o límite por IP' );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '13. Accesibilidad' );
$sin_etiqueta = 0; $sin_nombre = 0;
foreach ( $php_files as $f ) {
	if ( strpos( $f, 'scripts' ) !== false ) continue;
	$s = file_get_contents( $f );
	preg_match_all( '/<label\b.*?<\/label>/s', $s, $labels, PREG_OFFSET_CAPTURE );
	preg_match_all( '/<(input|select|textarea)\b((?:[^>]|<\?php.*?\?>)*?)>/s', $s, $ii, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( $ii as $x ) {
		$attrs = $x[2][0];
		if ( preg_match( '/type\s*=\s*"(hidden|submit|button)"/', $attrs ) ) continue;
		if ( preg_match( '/\b(aria-label|aria-labelledby)\s*=/', $attrs ) ) continue;
		if ( preg_match( '/id="([^"]+)"/', $attrs, $idm ) && strpos( $s, 'for="' . $idm[1] . '"' ) !== false ) continue;
		$dentro = false;
		foreach ( $labels[0] as $lb ) {
			if ( $x[0][1] >= $lb[1] && $x[0][1] < $lb[1] + strlen( $lb[0] ) ) { $dentro = true; break; }
		}
		if ( ! $dentro ) $sin_etiqueta++;
	}
	preg_match_all( '/<button\b((?:[^>]|<\?php.*?\?>)*?)>(.*?)<\/button>/s', $s, $bb, PREG_SET_ORDER );
	foreach ( $bb as $x ) {
		if ( preg_match( '/\b(aria-label|title)\s*=/', $x[1] ) ) continue;
		$txt = preg_replace( '/<[^>]+>/', '', preg_replace( '/<\?php.*?\?>/s', 'X', $x[2] ) );
		if ( '' === preg_replace( '/[^\w]/u', '', $txt ) ) $sin_nombre++;
	}
}
$sin_etiqueta ? mal( "$sin_etiqueta campo(s) de formulario sin etiqueta accesible" )
              : ok( 'todos los campos tienen etiqueta o aria-label' );
$sin_nombre ? mal( "$sin_nombre botón(es) sin nombre accesible" )
            : ok( 'todos los botones tienen nombre accesible' );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '14. SEO de las URLs de herramientas' );
// Las 54 herramientas viven en direcciones creadas por una regla de reescritura. Sin canonical
// propio, el de WordPress las declara todas copias de /herramientas/ y Google indexa solo una.
if ( strpos( $fn, "remove_action( 'wp_head', 'rel_canonical' )" ) === false ) {
	mal( 'no se sustituye el canonical del core: las 54 herramientas apuntarán a /herramientas/' );
} else {
	ok( 'el canonical del core está sustituido' );
}
if ( strpos( $fn, 'rau_url_canonica()' ) === false || strpos( $fn, 'og:url' ) === false ) {
	aviso( 'revisa que og:url use rau_url_canonica()' );
} elseif ( preg_match( '/og:url.*?rau_url_canonica\(\)/s', $fn ) ) {
	ok( 'og:url usa la URL canónica de cada herramienta' );
} else {
	mal( 'og:url no usa rau_url_canonica(): todas las herramientas se comparten con la misma URL' );
}
if ( strpos( $fn, 'wp_register_sitemap_provider' ) === false ) {
	mal( 'las herramientas no están registradas en el sitemap' );
} else {
	ok( 'las herramientas se registran en el sitemap' );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '15. Trampas conocidas de Maidenhead (en TODOS los archivos)' );
// Tres errores distintos que aparecieron en copias repartidas por el tema. La comprobación 10
// solo mira cuatro archivos; esta recorre los 36, que es como se escapó la copia de single.php.
$problemas = array();
foreach ( $php_files as $f ) {
	$s = file_get_contents( $f );
	$b = basename( $f );
	// a) 0.0833333 / 0.0416667 son 1/12 y 1/24 truncados: al dividir, una coordenada justo en el
	//    límite del subcuadro cae en la letra anterior. Hay que multiplicar por 12 y 24.
	if ( preg_match( '#/\s*0\.0(?:833333|416667)#', $s ) ) {
		$problemas[] = "$b divide por 1/12 o 1/24 truncado en vez de multiplicar";
	}
	// b) Sumar el centro del cuadro (+1 / +0.5) Y ADEMÁS el del subcuadro: hasta 124 km de error.
	if ( preg_match( '/-\s*180\s*\+\s*1\b/', $s ) && preg_match( '/charCodeAt\(\s*4\s*\)/', $s ) ) {
		$problemas[] = "$b suma el centro del cuadro y el del subcuadro a la vez (error de ~124 km)";
	}
	// c) El alfabeto de CAMPOS tiene 18 letras (A–R) pero los SUBCUADROS usan 24 (a–x).
	//    Reutilizar el de 18 devuelve undefined en una de cada cuatro posiciones del planeta.
	if ( preg_match( "/'ABCDEFGHIJKLMNOPQR'/", $s ) && preg_match( '/toLowerCase\(\)\s*\[/', $s ) ) {
		$problemas[] = "$b usa el alfabeto de 18 letras para los subcuadros (devuelve undefined)";
	}
}
$problemas ? mal( implode( '; ', $problemas ) )
           : ok( 'ninguna de las tres trampas conocidas en los ' . count( $php_files ) . ' archivos' );

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '16. El JavaScript de Herramientas se sirve en línea' );
// Se intentó servirlo como archivo aparte y falló dos veces en producción: con regla de
// reescritura devolvía 404 (página entera sin JavaScript) y por parámetro de consulta, HTTP 500.
// Esta comprobación existe para que nadie lo reintente sin darse cuenta de que ya se probó.
// Desde la 19.49.0 se sirve como archivo estático en uploads, pero solo si el servidor comprobó
// que lo entrega como JavaScript, y con respaldo en línea si no llega a ejecutarse.
if ( strpos( $html, "include get_template_directory() . '/inc/herramientas-scripts.php'" ) === false ) {
	mal( 'la página ya no incluye el JS: sin él no hay respaldo en línea' );
} elseif ( strpos( $html, 'rau_js_estatico(' ) !== false && ( strpos( $html, 'rauJsFallo' ) === false || strpos( $html, 'echo $rau_js' ) === false ) ) {
	mal( 'el archivo estático no tiene respaldo: falta rauJsFallo() o la versión en línea' );
} else {
	ok( 'archivo estático comprobado, con respaldo en línea si no llega a ejecutarse' );
}
if ( strpos( $js, 'window.RAU_JS_COMPLETO' ) === false || strpos( $html, 'RAU_JS_COMPLETO' ) === false ) {
	mal( 'falta el vigilante de arranque: si el JS muere, los paneles se quedarán diciendo "Cargando…" sin avisar' );
} else {
	ok( 'el vigilante avisa si el JavaScript no llega a ejecutarse' );
}
if ( strpos( $html, 'window.RAU_INIT' ) === false ) {
	mal( 'falta window.RAU_INIT: la página no le dice al script qué herramienta abrir' );
} else {
	ok( 'window.RAU_INIT se publica antes del script' );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '17. Sintaxis JavaScript (node --check)' );
// php -l no mira el JavaScript que vive dentro de los .php: un paréntesis de más pasa el lint y el
// navegador aborta el <script> entero. Cada bloque PHP se sustituye por un 0 (conservando los
// saltos de línea para que los números de línea coincidan) y cada <script> se valida por
// separado, igual que lo trata el navegador.
$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
if ( $node === '' ) {
	aviso( 'node no está instalado: no se puede validar la sintaxis JavaScript' );
} else {
	$neutro = function ( $s ) {
		return preg_replace_callback( '/<\?php.*?\?>/s', function ( $m ) {
			return '0' . str_repeat( "\n", substr_count( $m[0], "\n" ) );
		}, $s );
	};
	$bloques = array(); // [ etiqueta, código ]
	foreach ( array_merge( $php_files, glob( "$raiz/assets/*.js" ) ) as $f ) {
		$s = file_get_contents( $f );
		$b = basename( $f );
		if ( $b === 'herramientas-scripts.php' || $b === 'service-worker-src.php' ) {
			// Archivos que son JavaScript entero tras la cabecera PHP.
			$bloques[] = array( $b, $neutro( preg_replace_callback( '/^<\?php.*?\?>/s', function ( $m ) {
				return str_repeat( "\n", substr_count( $m[0], "\n" ) );
			}, $s, 1 ) ) );
		} elseif ( substr( $b, -3 ) === '.js' ) {
			$bloques[] = array( $b, $s );
		} else {
			preg_match_all( '#<script(?![^>]*\bsrc=)(?![^>]*type="application/ld\+json")[^>]*>(.*?)</script>#s', $s, $mm, PREG_OFFSET_CAPTURE );
			foreach ( $mm[1] as $m ) {
				$linea = substr_count( substr( $s, 0, $m[1] ), "\n" ) + 1;
				$bloques[] = array( "$b:$linea", $neutro( $m[0] ) );
			}
		}
	}
	$tmp = tempnam( sys_get_temp_dir(), 'raujs' ) . '.js';
	$errores = array();
	foreach ( $bloques as $bl ) {
		file_put_contents( $tmp, $bl[1] );
		exec( escapeshellarg( $node ) . ' --check ' . escapeshellarg( $tmp ) . ' 2>&1', $salida, $rc );
		if ( $rc !== 0 ) {
			$msg = '';
			foreach ( $salida as $l ) { if ( preg_match( '/Error/', $l ) ) { $msg = trim( $l ); break; } }
			$donde = '';
			if ( preg_match( '/:(\d+)$/m', implode( "\n", $salida ), $ml ) ) $donde = ' (línea ' . $ml[1] . ' del bloque)';
			$errores[] = $bl[0] . $donde . ': ' . $msg;
		}
		$salida = array();
	}
	@unlink( $tmp );
	if ( $errores ) {
		mal( count( $errores ) . ' bloque(s) de JavaScript no compilan' );
		foreach ( $errores as $e ) echo "          $e\n";
	} else {
		ok( count( $bloques ) . ' bloques de JavaScript compilan' );
	}
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '18. Cada URL de herramienta muestra su herramienta' );
// El catálogo vive dentro del modo "Catálogo" de la consola. activateCategory() activaba el panel
// sin pasar a ese modo y la herramienta quedaba en un contenedor oculto: en producción, 0 de las 60
// URLs /herramientas/{id}/ mostraban su herramienta, y ninguna comprobación lo veía.
if ( ! preg_match( '/function activateCategory\(.*?\n\t\}\n/s', $js, $m ) ) {
	mal( 'no se encuentra activateCategory()' );
} elseif ( strpos( $m[0], 'data-modo="catalogo"' ) === false ) {
	mal( 'activateCategory() no pasa al modo Catálogo: el panel se abre dentro de un contenedor oculto' );
} else {
	ok( 'activateCategory() pasa al modo Catálogo antes de mostrar el panel' );
}
// Un iframe de terceros con src se descarga aunque su panel esté oculto (Chromium no aplaza los
// iframes con display:none, ni con loading="lazy"). DXheat pesaba 1,8 MB en cada herramienta.
if ( preg_match_all( '#<iframe\b[^>]*\ssrc="https?://#', $html, $mm ) ) {
	mal( count( $mm[0] ) . ' iframe(s) de terceros con src en Herramientas: se cargan en las 60 URLs aunque nadie abra su panel. Usa data-src' );
} else {
	ok( 'los iframes de terceros esperan a que se abra su panel (data-src)' );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '19. Constantes de un bloque leídas desde otro' );
// Cada herramienta vive en su propio (function(){ … })(). RAU_QTH_MAPA se declaraba dentro del
// bloque del mapa y "Ahora mismo, ¿qué trabajo?" la leía desde el suyo: ReferenceError, atrapado
// por un .catch() que mostraba "No se pudieron leer las condiciones" con los datos ya descargados.
// Busca nombres EN_MAYÚSCULAS declarados (var, let, const) en un bloque y usados en otro que no los
// declara ni los toma de window. Las declaradas al inicio de la línea (fuera de todo bloque) son
// globales a propósito, como MORSE o PFX_GEO, y se pueden leer desde cualquier herramienta.
$bloques_iife = preg_split( '/^\}\)\(\);\s*$/m', $js );
preg_match_all( '/^(?:var|let|const)\s+([A-Z][A-Z0-9_]{3,})\s*=/m', $js, $globales );
$declara = array_fill_keys( $globales[1], null );
foreach ( $bloques_iife as $i => $b ) {
	if ( preg_match_all( '/\b(?:var|let|const)\s+([A-Z][A-Z0-9_]{3,})\s*=/', $b, $mm ) ) {
		foreach ( $mm[1] as $n ) {
			if ( array_key_exists( $n, $declara ) && null === $declara[ $n ] ) continue;
			$declara[ $n ][] = $i;
		}
	}
}
$fugas = array();
foreach ( $declara as $n => $donde ) {
	if ( null === $donde ) continue;
	foreach ( $bloques_iife as $i => $b ) {
		if ( in_array( $i, $donde, true ) ) continue;
		if ( preg_match( '/(?<![\w.$])' . $n . '\b/', preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $b ) ) ) $fugas[] = "$n (declarada en el bloque " . ( $donde[0] + 1 ) . ', usada en el ' . ( $i + 1 ) . ')';
	}
}
if ( $fugas ) {
	mal( count( $fugas ) . ' constante(s) leídas fuera del bloque que las declara' );
	foreach ( array_unique( $fugas ) as $f ) echo "          $f\n";
} else {
	ok( count( $declara ) . ' constantes en mayúsculas, cada una usada solo donde se declara' );
}

/* ─────────────────────────────────────────────────────────────────────── */
titulo( '20. Funciones de un bloque llamadas desde otro' );
// 19.76.0: rauGridACoords, rauDistanciaRumbo y latLngToMH se declaraban dentro de la función que envuelve
// desde la consola hasta CW, y Azimuth, Cobertura de Repetidor y Predicción de Pasadas, que van fuera de
// ella, las llamaban: «rauGridACoords is not defined» al pulsar Calcular, en producción. La 19 no lo veía
// porque mira solo nombres EN_MAYÚSCULAS y parte el archivo por los «})();» del margen.
// Aquí: se vacían cadenas, comentarios y expresiones regulares, se mide la profundidad de llaves y, para
// cada bloque de nivel superior, se buscan llamadas NOMBRE( a funciones que el bloque no declara, que no
// existen en el nivel superior ni en window, y que otro bloque sí declara.
$neutro_js = function ( $s ) {
	$s = preg_replace_callback( '/<\?php.*?\?>/s', function ( $m ) { return '0' . preg_replace( '/[^\n]/', ' ', substr( $m[0], 1 ) ); }, $s );
	$n = strlen( $s ); $o = $s; $prev = ''; $i = 0;
	while ( $i < $n ) {
		$c = $s[ $i ]; $d = $i + 1 < $n ? $s[ $i + 1 ] : '';
		if ( '/' === $c && '/' === $d ) { $j = strpos( $s, "\n", $i ); $j = false === $j ? $n : $j; for ( $k = $i; $k < $j; $k++ ) $o[ $k ] = ' '; $i = $j; continue; }
		if ( '/' === $c && '*' === $d ) { $j = strpos( $s, '*/', $i + 2 ); $j = false === $j ? $n : $j + 2; for ( $k = $i; $k < $j; $k++ ) if ( "\n" !== $s[ $k ] ) $o[ $k ] = ' '; $i = $j; continue; }
		$regex = '/' === $c && ( '' === $prev || false !== strpos( '(,=:[!&|?{};+-*%<>~^', $prev )
			|| 'x' === $prev && preg_match( '/(?<![\w$.])(?:return|typeof|case|in|of|new|delete|void|throw|else|do)\s*$/', substr( $s, max( 0, $i - 12 ), min( $i, 12 ) ) ) );
		if ( "'" === $c || '"' === $c || '`' === $c || $regex ) {
			$cierre = $regex ? '/' : $c; $j = $i + 1; $clase = false;
			while ( $j < $n ) {
				if ( '\\' === $s[ $j ] ) { $j += 2; continue; }
				if ( $regex && '[' === $s[ $j ] ) $clase = true;
				elseif ( $regex && ']' === $s[ $j ] ) $clase = false;
				elseif ( $s[ $j ] === $cierre && ! $clase ) break;
				if ( "\n" === $s[ $j ] && '`' !== $c ) break;
				$j++;
			}
			for ( $k = $i + 1; $k < $j && $k < $n; $k++ ) if ( "\n" !== $s[ $k ] ) $o[ $k ] = ' ';
			$i = $j + 1; $prev = 'x'; continue;
		}
		if ( ! ctype_space( $c ) ) $prev = ( ctype_alnum( $c ) || '_' === $c || '$' === $c || ')' === $c || ']' === $c ) ? 'x' : $c;
		$i++;
	}
	return $o;
};
$jn = $neutro_js( $js );
$tramos = array(); $prof = 0; $ini = null; $nivel0 = '';
for ( $i = 0, $n = strlen( $jn ); $i < $n; $i++ ) {
	$c = $jn[ $i ];
	if ( '{' === $c ) { if ( 0 === $prof ) $ini = $i; $prof++; }
	elseif ( '}' === $c ) { $prof--; if ( 0 === $prof && null !== $ini ) { $tramos[] = substr( $jn, $ini, $i - $ini + 1 ); $ini = null; } }
	elseif ( 0 === $prof ) $nivel0 .= $c;
}
// El nivel superior es lo que queda fuera de toda llave, medido, no por la sangría: las funciones del
// envoltorio también empiezan en el margen y fue justo lo que escondió el fallo.
preg_match_all( '/\bfunction\s+([A-Za-z_$][\w$]*)\s*\(/', $nivel0, $f0 );
preg_match_all( '/\b(?:var|let|const)\s+([A-Za-z_$][\w$]*)/', $nivel0, $v0 );
preg_match_all( '/window\.([A-Za-z_$][\w$]*)\s*=(?!=)/', $jn, $w0 );
$global = array_fill_keys( array_merge( $f0[1], $v0[1], $w0[1] ), true );
$declaradas = array();
foreach ( $tramos as $t => $tx ) if ( preg_match_all( '/\bfunction\s+([A-Za-z_$][\w$]*)\s*\(/', $tx, $m ) ) foreach ( $m[1] as $nom ) $declaradas[ $nom ][ $t ] = true;
$rotas = array();
foreach ( $tramos as $t => $tx ) {
	if ( ! preg_match_all( '/(?<![\w$.])([A-Za-z_$][\w$]*)\s*\(/', $tx, $m ) ) continue;
	foreach ( array_unique( $m[1] ) as $nom ) {
		if ( isset( $global[ $nom ] ) || ! isset( $declaradas[ $nom ] ) || isset( $declaradas[ $nom ][ $t ] ) ) continue;
		if ( preg_match( '/\b(?:var|let|const)\s+' . preg_quote( $nom, '/' ) . '\b|typeof\s+' . preg_quote( $nom, '/' ) . '\b/', $tx ) ) continue;
		$rotas[] = $nom . ' (declarada en el bloque ' . ( array_key_first( $declaradas[ $nom ] ) + 1 ) . ', llamada desde el ' . ( $t + 1 ) . ')';
	}
}
if ( $rotas ) {
	mal( count( $rotas ) . ' llamada(s) a funciones que el bloque no alcanza' );
	foreach ( array_unique( $rotas ) as $f ) echo "          $f\n";
} else {
	ok( count( $tramos ) . ' bloques de nivel superior: cada función llamada existe donde se llama' );
}

/* ─────────────────────────────────────────────────────────────────────── */
echo "\n" . str_repeat( '=', 72 ) . "\n";
if ( $fallos ) {
	echo "\033[31m$fallos comprobación(es) fallan\033[0m";
	if ( $avisos ) echo " · $avisos aviso(s)";
	echo "\n";
	exit( 1 );
}
echo "\033[32mTodo pasa\033[0m" . ( $avisos ? " · $avisos aviso(s) para revisar a mano" : '' ) . "\n";
exit( 0 );
