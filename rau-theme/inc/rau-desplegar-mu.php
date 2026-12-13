<?php
/**
 * Plugin Name: RAU — despliegue del tema
 * Description: Instala el tema rau-theme desde un commit de GitHub (DanielMontoyaData/rau-theme). Lo escribe el propio tema en mu-plugins; no se edita aquí.
 * Version: 1
 *
 * Por qué existe: sin FTP ni SSH, cada versión del tema había que subirla a mano por
 * wp-admin. Esta ruta REST (solo administradores con install_themes) baja el zip de un
 * commit concreto de GitHub y lo instala con el Theme_Upgrader del core.
 *
 * Por qué es un mu-plugin y no parte del tema: en las peticiones a esta ruta el tema NO se
 * carga (filtros template/stylesheet de abajo). Si una versión rompe el sitio con un error
 * fatal, la ruta sigue viva y basta desplegar el commit anterior.
 *
 * Fuente: rau-theme/inc/rau-desplegar-mu.php. El tema la copia a wp-content/mu-plugins/ al
 * cambiar de versión; editar la copia de mu-plugins se pierde en el siguiente despliegue.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

const RAU_DESPLIEGUE_REPO = 'DanielMontoyaData/rau-theme';
const RAU_DESPLIEGUE_TEMA = 'rau-theme';

function rau_despliegue_es_peticion() {
	$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	$ruta  = isset( $_GET['rest_route'] ) ? (string) $_GET['rest_route'] : '';
	return false !== strpos( $uri, '/wp-json/rau-despliegue/v1/' ) || 0 === strpos( $ruta, '/rau-despliegue/v1/' );
}

// El tema no se carga en estas peticiones: un functions.php roto no puede tumbar la ruta que lo arregla.
if ( rau_despliegue_es_peticion() ) {
	$rau_sin_tema = function() { return 'rau-despliegue-sin-tema'; };
	add_filter( 'template', $rau_sin_tema, 9999 );
	add_filter( 'stylesheet', $rau_sin_tema, 9999 );
	// Después de que wp-settings.php decidió qué functions.php incluir, el tema vuelve a ser el
	// real para que el Theme_Upgrader sepa que está reemplazando el tema activo.
	add_action( 'after_setup_theme', function() use ( $rau_sin_tema ) {
		remove_filter( 'template', $rau_sin_tema, 9999 );
		remove_filter( 'stylesheet', $rau_sin_tema, 9999 );
	}, 0 );
}

/** readme.html y license.txt delatan la versión exacta de WordPress; cada actualización del core los repone. */
function rau_despliegue_borrar_sobrantes() {
	$borrados = array();
	foreach ( array( 'readme.html', 'license.txt' ) as $f ) {
		$ruta = ABSPATH . $f;
		if ( file_exists( $ruta ) && @unlink( $ruta ) ) $borrados[] = $f;
	}
	return $borrados;
}
add_action( '_core_updated_successfully', 'rau_despliegue_borrar_sobrantes' );

function rau_despliegue_purgar() {
	do_action( 'litespeed_purge_all' ); // LiteSpeed Cache guarda también las cabeceras
	if ( function_exists( 'wp_opcache_invalidate_directory' ) ) {
		wp_opcache_invalidate_directory( get_theme_root() . '/' . RAU_DESPLIEGUE_TEMA );
	}
}

function rau_despliegue_version_instalada() {
	wp_clean_themes_cache( false );
	$t = wp_get_theme( RAU_DESPLIEGUE_TEMA );
	return $t->exists() ? (string) $t->get( 'Version' ) : '';
}

/** Copia la versión de este archivo que trae el tema recién instalado. */
function rau_despliegue_actualizar_mu() {
	$origen  = get_theme_root() . '/' . RAU_DESPLIEGUE_TEMA . '/inc/rau-desplegar-mu.php';
	$destino = WPMU_PLUGIN_DIR . '/rau-desplegar.php';
	if ( ! is_readable( $origen ) ) return false;
	if ( file_exists( $destino ) && md5_file( $origen ) === md5_file( $destino ) ) return true;
	return (bool) @copy( $origen, $destino );
}

add_action( 'rest_api_init', function() {
	$permiso = function() { return current_user_can( 'install_themes' ); };

	register_rest_route( 'rau-despliegue/v1', '/estado', array(
		'methods'             => 'GET',
		'permission_callback' => $permiso,
		'callback'            => function() {
			return array(
				'tema'       => rau_despliegue_version_instalada(),
				'activo'     => get_option( 'stylesheet' ),
				'sha'        => get_option( 'rau_despliegue_sha', '' ),
				'fecha'      => get_option( 'rau_despliegue_fecha', '' ),
				'sobrantes'  => array_values( array_filter( array( 'readme.html', 'license.txt' ), function( $f ) { return file_exists( ABSPATH . $f ); } ) ),
				'wp'         => get_bloginfo( 'version' ),
				'php'        => PHP_VERSION,
			);
		},
	) );

	register_rest_route( 'rau-despliegue/v1', '/purgar', array(
		'methods'             => 'POST',
		'permission_callback' => $permiso,
		'callback'            => function() {
			rau_despliegue_purgar();
			return array( 'ok' => true, 'borrados' => rau_despliegue_borrar_sobrantes() );
		},
	) );

	register_rest_route( 'rau-despliegue/v1', '/tema', array(
		'methods'             => 'POST',
		'permission_callback' => $permiso,
		'args'                => array(
			// Solo un SHA completo: una rama o etiqueta podría moverse entre la revisión y la instalación.
			'sha' => array( 'required' => true, 'validate_callback' => function( $v ) { return is_string( $v ) && preg_match( '/^[0-9a-f]{40}$/', $v ); } ),
		),
		'callback'            => function( WP_REST_Request $req ) {
			$sha = $req->get_param( 'sha' );
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			require_once ABSPATH . 'wp-admin/includes/theme.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

			$antes = rau_despliegue_version_instalada();
			$zip   = download_url( 'https://codeload.github.com/' . RAU_DESPLIEGUE_REPO . '/zip/' . $sha, 120 );
			if ( is_wp_error( $zip ) ) return new WP_Error( 'rau_descarga', $zip->get_error_message(), array( 'status' => 502 ) );

			// El zip de GitHub trae rau-theme-<sha>/{README.md, rau-theme/}: el tema es la carpeta interior.
			$elegir = function( $source ) {
				if ( is_wp_error( $source ) ) return $source;
				$interior = trailingslashit( $source ) . RAU_DESPLIEGUE_TEMA . '/';
				return file_exists( $interior . 'style.css' ) ? $interior : new WP_Error( 'rau_zip', 'El commit no trae rau-theme/style.css.' );
			};
			add_filter( 'upgrader_source_selection', $elegir, 1 );

			$skin     = new Automatic_Upgrader_Skin();
			$upgrader = new Theme_Upgrader( $skin );
			$r        = $upgrader->install( $zip, array( 'overwrite_package' => true, 'clear_update_cache' => true ) );
			remove_filter( 'upgrader_source_selection', $elegir, 1 );
			@unlink( $zip );

			if ( is_wp_error( $r ) || ! $r ) {
				$msg = is_wp_error( $r ) ? $r->get_error_message() : ( is_wp_error( $skin->result ) ? $skin->result->get_error_message() : 'Instalación fallida' );
				return new WP_Error( 'rau_instalar', $msg, array( 'status' => 500, 'mensajes' => $skin->get_upgrade_messages() ) );
			}

			update_option( 'rau_despliegue_sha', $sha, false );
			update_option( 'rau_despliegue_fecha', gmdate( 'c' ), false );
			$mu = rau_despliegue_actualizar_mu();
			rau_despliegue_purgar();
			return array(
				'ok'       => true,
				'antes'    => $antes,
				'ahora'    => rau_despliegue_version_instalada(),
				'sha'      => $sha,
				'mu'       => $mu,
				'borrados' => rau_despliegue_borrar_sobrantes(),
			);
		},
	) );
} );
