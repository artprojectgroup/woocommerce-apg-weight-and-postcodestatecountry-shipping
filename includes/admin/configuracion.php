<?php
/**
 * Protección de la configuración de WC - APG Weight Shipping: copias de seguridad de cada método,
 * migraciones versionadas de sus ajustes y tarifas en CSV.
 *
 * Por qué existe: las reseñas de una estrella del plugin hablan todas de lo mismo, tarifas que
 * cambian o desaparecen al actualizar. Desde aquí:
 * - Antes de guardar los ajustes de un método y antes de cualquier cambio de versión se guarda una
 *   copia de lo que había (las cinco últimas por método), que se recupera con un botón.
 * - La configuración lleva su propio número de versión. Si una versión necesita transformar los
 *   ajustes, lo declara en apg_shipping_migraciones(); la transformación se valida antes de escribir
 *   nada y, si algo no cuadra en un solo método, no se escribe en ninguno y se avisa en el escritorio.
 * - Las tarifas se exportan e importan en CSV. La importación valida todas las filas y, si una sola
 *   falla, no cambia nada y dice cuáles son; si todas valen, rellena el campo de tarifas para que se
 *   revise y se guarde como cualquier otro cambio.
 *
 * @package WC-APG-Weight-Shipping
 * @subpackage Includes/Admin
 * @author Art Project Group
 */

// Igual no deberías poder abrirme.
defined( 'ABSPATH' ) || exit;

/**
 * Devuelve el identificador de instancia si la opción es la de ajustes de un método de este plugin.
 *
 * @param string $opcion Nombre de la opción.
 * @return int Identificador de la instancia, o 0 si la opción no es de este plugin.
 */
function apg_shipping_instancia_de_opcion( $opcion ) {
	return preg_match( '/^woocommerce_apg_shipping_(\d+)_settings$/', (string) $opcion, $coincidencias ) ? absint( $coincidencias[ 1 ] ) : 0;
}

/**
 * Guarda una copia de los ajustes de un método. Si la última copia es idéntica no se repite.
 *
 * @param int    $instancia Identificador de la instancia.
 * @param array  $ajustes   Ajustes que se guardan.
 * @param string $motivo    «guardado», «actualizacion» o «restauracion».
 * @return void
 */
function apg_shipping_guarda_copia( $instancia, $ajustes, $motivo ) {
	$instancia = absint( $instancia );
	if ( ! $instancia || ! is_array( $ajustes ) || empty( $ajustes ) ) {
		return;
	}

	$copias = get_option( 'apg_shipping_copias', [] );
	$copias = is_array( $copias ) ? $copias : [];
	$lista  = isset( $copias[ $instancia ] ) && is_array( $copias[ $instancia ] ) ? $copias[ $instancia ] : [];
	$ultima = end( $lista );

	if ( is_array( $ultima ) && isset( $ultima[ 'ajustes' ] ) && $ultima[ 'ajustes' ] === $ajustes ) {
		return;
	}

	$lista[] = [
		'fecha'   => time(),
		'motivo'  => $motivo,
		'version' => (string) get_option( 'apg_shipping_version_configuracion', '' ),
		'ajustes' => $ajustes,
	];

	$copias[ $instancia ] = array_slice( $lista, -5 ); // Las cinco últimas de cada método.
	update_option( 'apg_shipping_copias', $copias, false );
}

/**
 * Copia los ajustes de un método justo antes de que se sobrescriban, sea desde su pantalla, desde
 * otro plugin o desde una restauración. Así cualquier cambio se puede deshacer.
 *
 * @param string $opcion  Nombre de la opción.
 * @param mixed  $antes   Valor anterior.
 * @param mixed  $despues Valor nuevo.
 * @return void
 */
function apg_shipping_copia_antes_de_guardar( $opcion, $antes, $despues ) {
	$instancia = apg_shipping_instancia_de_opcion( $opcion );
	if ( ! $instancia || $antes === $despues ) {
		return;
	}

	apg_shipping_guarda_copia( $instancia, $antes, ! empty( $GLOBALS[ 'apg_shipping_restaurando' ] ) ? 'restauracion' : 'guardado' );
}
add_action( 'update_option', 'apg_shipping_copia_antes_de_guardar', 10, 3 );

/**
 * Migraciones de la configuración, por la versión del plugin que las introduce.
 *
 * Cada migración recibe los ajustes de un método y devuelve los ajustes transformados. Una versión
 * que cambie el formato de los ajustes o el significado de una tarifa tiene que traer aquí su
 * migración: es la única vía por la que una actualización puede tocar la configuración guardada.
 *
 * @return array<string, callable> Versión => función de migración, en orden de versión.
 */
function apg_shipping_migraciones() {
	return [];
}

/**
 * Cuenta las tarifas que el motor de cálculo reconoce en un texto de tarifas.
 *
 * @param string $tarifas Texto de tarifas, una por línea.
 * @return int
 */
function apg_shipping_cuenta_tarifas( $tarifas ) {
	return count( apg_shipping_tarifas_a_filas( (string) $tarifas ) );
}

/**
 * Comprueba que una migración no ha perdido nada por el camino.
 *
 * @param array $antes   Ajustes antes de migrar.
 * @param mixed $despues Ajustes después de migrar.
 * @return string Motivo del fallo, o cadena vacía si la migración es válida.
 */
function apg_shipping_valida_migracion( $antes, $despues ) {
	if ( ! is_array( $despues ) ) {
		return __( 'the migrated settings are not valid.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' );
	}

	$perdidos = array_diff( array_keys( $antes ), array_keys( $despues ) );
	if ( ! empty( $perdidos ) ) {
		// translators: %s is a comma-separated list of setting keys.
		return sprintf( __( 'these settings would be lost: %s.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), implode( ', ', $perdidos ) );
	}

	if ( apg_shipping_cuenta_tarifas( $antes[ 'tarifas' ] ?? '' ) !== apg_shipping_cuenta_tarifas( $despues[ 'tarifas' ] ?? '' ) ) {
		return __( 'the number of shipping rates would change.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' );
	}

	return '';
}

/**
 * Pone al día la configuración guardada cuando cambia la versión del plugin.
 *
 * Primero copia los ajustes de todos los métodos; después aplica en memoria las migraciones
 * pendientes y valida cada resultado. Sólo si todos los métodos pasan se escriben los cambios y
 * se apunta la versión nueva. Si uno falla, no se escribe nada, la versión no se apunta y el
 * escritorio avisa: el método sigue con la configuración que tenía en lugar de calcular con una
 * configuración a medio transformar.
 *
 * @return void
 */
function apg_shipping_actualiza_configuracion() {
	global $wpdb;

	$anterior = (string) get_option( 'apg_shipping_version_configuracion', '' );
	if ( VERSION_apg_shipping === $anterior ) {
		return;
	}

	// Una sola petición a la vez: dos cargas simultáneas no deben migrar dos veces.
	$cerrojo = (int) get_option( 'apg_shipping_migrando', 0 );
	if ( $cerrojo && $cerrojo > time() - 5 * MINUTE_IN_SECONDS ) {
		return;
	}
	update_option( 'apg_shipping_migrando', time(), false );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No hay función de WordPress para listar opciones por patrón; sólo se ejecuta una vez por versión.
	$opciones = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\_apg\_shipping\_%\_settings'" );

	$ajustes = [];
	foreach ( (array) $opciones as $opcion ) {
		$instancia = apg_shipping_instancia_de_opcion( $opcion );
		$valor     = get_option( $opcion );
		if ( $instancia && is_array( $valor ) ) {
			$ajustes[ $instancia ] = $valor;
			apg_shipping_guarda_copia( $instancia, $valor, 'actualizacion' );
		}
	}

	// Migraciones pendientes: las de versiones posteriores a la anterior y no posteriores a la actual.
	// Una instalación sin versión apuntada viene de antes de que existiera este registro.
	$origen     = '' === $anterior ? '0' : $anterior;
	$pendientes = [];
	foreach ( apg_shipping_migraciones() as $version => $migracion ) {
		if ( version_compare( $origen, $version, '<' ) && version_compare( $version, VERSION_apg_shipping, '<=' ) && is_callable( $migracion ) ) {
			$pendientes[ $version ] = $migracion;
		}
	}

	$nuevos = [];
	$fallos = [];
	foreach ( $ajustes as $instancia => $valor ) {
		$resultado = $valor;
		try {
			foreach ( $pendientes as $migracion ) {
				$resultado = call_user_func( $migracion, $resultado );
			}
			$fallo = apg_shipping_valida_migracion( $valor, $resultado );
		} catch ( Throwable $error ) {
			$fallo = $error->getMessage();
		}

		if ( '' !== $fallo ) {
			$fallos[ $instancia ] = $fallo;
		} elseif ( $resultado !== $valor ) {
			$nuevos[ $instancia ] = $resultado;
		}
	}

	if ( ! empty( $fallos ) ) {
		update_option(
			'apg_shipping_aviso_migracion',
			[
				'version' => VERSION_apg_shipping,
				'fallos'  => $fallos,
			],
			false
		);
		delete_option( 'apg_shipping_migrando' );

		return;
	}

	foreach ( $nuevos as $instancia => $valor ) {
		update_option( 'woocommerce_apg_shipping_' . $instancia . '_settings', $valor );
	}

	update_option( 'apg_shipping_version_configuracion', VERSION_apg_shipping );
	delete_option( 'apg_shipping_aviso_migracion' );
	delete_option( 'apg_shipping_migrando' );
}
add_action( 'init', 'apg_shipping_actualiza_configuracion', 1 );

/**
 * Avisa en el escritorio de una migración que no se ha podido aplicar.
 *
 * @return void
 */
function apg_shipping_aviso_migracion() {
	$aviso = get_option( 'apg_shipping_aviso_migracion' );
	if ( empty( $aviso[ 'fallos' ] ) || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p><strong>WC - APG Weight Shipping</strong>: ';
	echo esc_html(
		sprintf(
			// translators: %s is the plugin version.
			__( 'the settings of these shipping methods could not be updated to version %s, so nothing has been changed and they keep the settings they had. Please contact support before editing them.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ),
			$aviso[ 'version' ]
		)
	);
	echo '</p><ul>';
	foreach ( $aviso[ 'fallos' ] as $instancia => $fallo ) {
		echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping&instance_id=' . absint( $instancia ) ) ) . '">' . esc_html( sprintf( '#%d', $instancia ) ) . '</a>: ' . esc_html( $fallo ) . '</li>';
	}
	echo '</ul></div>';
}
add_action( 'admin_notices', 'apg_shipping_aviso_migracion' );

/**
 * Restaura una copia de los ajustes de un método.
 *
 * La restauración pasa por update_option(), así que lo que había antes también queda copiado y la
 * restauración se puede deshacer con el mismo botón.
 *
 * @return void
 */
function apg_shipping_restaura_copia() {
	$instancia = isset( $_GET[ 'instance_id' ] ) ? absint( wp_unslash( $_GET[ 'instance_id' ] ) ) : 0;
	$indice    = isset( $_GET[ 'copia' ] ) ? absint( wp_unslash( $_GET[ 'copia' ] ) ) : -1;

	check_admin_referer( 'apg_shipping_restaura_' . $instancia );
	if ( ! current_user_can( 'manage_woocommerce' ) || ! apg_shipping_es_metodo_de_envio( 'apg_shipping', $instancia ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), 403 );
	}

	$copias  = get_option( 'apg_shipping_copias', [] );
	$ajustes = $copias[ $instancia ][ $indice ][ 'ajustes' ] ?? null;
	$estado  = 'error';
	if ( is_array( $ajustes ) ) {
		$GLOBALS[ 'apg_shipping_restaurando' ] = true;
		update_option( 'woocommerce_apg_shipping_' . $instancia . '_settings', $ajustes );
		$GLOBALS[ 'apg_shipping_restaurando' ] = false;

		// Las tarifas calculadas que WooCommerce guarda en sesión dejan de valer.
		WC_Cache_Helper::get_transient_version( 'shipping', true );
		delete_transient( 'apg_shipping_icono_' . $instancia );
		$estado = 'ok';
	}

	wp_safe_redirect(
		add_query_arg(
			[
				'apg_restaurada' => $estado,
				'apg_nonce'      => wp_create_nonce( 'apg_shipping_restaurada_' . $instancia ),
			],
			admin_url( 'admin.php?page=wc-settings&tab=shipping&instance_id=' . $instancia )
		)
	);
	exit;
}
add_action( 'admin_post_apg_shipping_restaura', 'apg_shipping_restaura_copia' );

/**
 * Cabeceras de las columnas del CSV de tarifas.
 *
 * @return string[]
 */
function apg_shipping_columnas_csv() {
	return [ 'weight', 'cost', 'shipping_class', 'dimensions' ];
}

/**
 * Comprueba si un valor es una medida «LxWxH».
 *
 * @param string $valor Valor.
 * @return bool
 */
function apg_shipping_es_medida( $valor ) {
	return (bool) preg_match( '/^\d+(?:\.\d+)?x\d+(?:\.\d+)?x\d+(?:\.\d+)?$/', strtolower( str_replace( ',', '.', trim( (string) $valor ) ) ) );
}

/**
 * Convierte el texto de tarifas en filas de CSV, interpretando cada línea igual que el motor de
 * cálculo (WC_apg_shipping::dame_tarifas()): las líneas que el motor descarta no se exportan.
 *
 * @param string $tarifas Texto de tarifas, una por línea.
 * @return array<int, string[]> Filas weight, cost, shipping_class, dimensions.
 */
function apg_shipping_tarifas_a_filas( $tarifas ) {
	$filas = [];

	foreach ( preg_split( '/\r\n|\r|\n/', (string) $tarifas ) as $linea ) {
		$partes = preg_split( '~\s*\|\s*~', preg_replace( '/\s+/', '', trim( $linea ) ) );
		if ( count( $partes ) < 2 ) {
			continue;
		}

		$fila = [ '', '', '', '' ];
		if ( apg_shipping_es_medida( $partes[ 0 ] ) ) {
			$fila[ 3 ] = $partes[ 0 ];
			$fila[ 1 ] = $partes[ 1 ];
			if ( isset( $partes[ 2 ] ) && ! apg_shipping_es_medida( $partes[ 2 ] ) ) {
				$fila[ 2 ] = $partes[ 2 ];
			}
		} else {
			$fila[ 0 ] = $partes[ 0 ];
			$fila[ 1 ] = $partes[ 1 ];
			foreach ( [ 2, 3 ] as $posicion ) {
				if ( ! isset( $partes[ $posicion ] ) || '' === $partes[ $posicion ] ) {
					continue;
				}
				if ( apg_shipping_es_medida( $partes[ $posicion ] ) ) {
					$fila[ 3 ] = $partes[ $posicion ];
				} elseif ( '' === $fila[ 2 ] ) {
					$fila[ 2 ] = $partes[ $posicion ];
				}
			}
		}

		$filas[] = $fila;
	}

	return $filas;
}

/**
 * Prepara un valor para el CSV.
 *
 * Una tarifa sólo puede llevar cifras, letras, punto, guion, guion bajo, signo más, la «x» de las
 * medidas y el % de los slugs codificados. Cualquier otra cosa no es una tarifa que el motor entienda,
 * así que se descarta: con eso el CSV no necesita comillas, no puede abrir fórmulas en una hoja de
 * cálculo (ninguna celda empieza por =, @, + o -) y esc_html() lo deja intacto al imprimirlo.
 *
 * @param string $valor Valor.
 * @return string Valor limpio, o cadena vacía si no es un valor de tarifa.
 */
function apg_shipping_celda_csv( $valor ) {
	$valor = str_replace( ',', '.', (string) $valor );

	return preg_match( '/^[A-Za-z0-9%_][A-Za-z0-9%._+\-]*$/', $valor ) ? $valor : '';
}

/**
 * Descarga las tarifas guardadas de un método en CSV.
 *
 * @return void
 */
function apg_shipping_exporta_csv() {
	$instancia = isset( $_GET[ 'instance_id' ] ) ? absint( wp_unslash( $_GET[ 'instance_id' ] ) ) : 0;

	check_admin_referer( 'apg_shipping_csv_' . $instancia );
	if ( ! current_user_can( 'manage_woocommerce' ) || ! apg_shipping_es_metodo_de_envio( 'apg_shipping', $instancia ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), 403 );
	}

	$ajustes = get_option( 'woocommerce_apg_shipping_' . $instancia . '_settings', [] );
	$lineas  = [ implode( ',', apg_shipping_columnas_csv() ) ];
	foreach ( apg_shipping_tarifas_a_filas( $ajustes[ 'tarifas' ] ?? '' ) as $fila ) {
		$lineas[] = implode( ',', array_map( 'apg_shipping_celda_csv', $fila ) );
	}

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="apg-shipping-rates-' . $instancia . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
	echo esc_html( "\xEF\xBB\xBF" . implode( "\r\n", $lineas ) . "\r\n" );
	exit;
}
add_action( 'admin_post_apg_shipping_exporta_csv', 'apg_shipping_exporta_csv' );

/**
 * Valida un CSV de tarifas y lo convierte al texto del campo de tarifas.
 *
 * Admite coma, punto y coma o tabulador como separador, con o sin fila de cabecera, y coma o punto
 * como separador decimal. Una fila que el motor de cálculo interpretaría de otra forma de la que
 * parece (un incremento sin su pareja, una clase de envío que no existe y
 * que acabaría aplicándose a todo el carrito) se rechaza con su motivo.
 *
 * @param string   $csv    Contenido del fichero.
 * @param string[] $clases Clases de envío admitidas (slugs).
 * @return array{tarifas: string, filas: int, errores: array<int, string>}
 */
function apg_shipping_csv_a_tarifas( $csv, $clases ) {
	$resultado = [
		'tarifas' => '',
		'filas'   => 0,
		'errores' => [],
	];

	$csv    = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $csv );
	$lineas = preg_split( '/\r\n|\r|\n/', $csv );
	$lineas = array_values( array_filter( $lineas, function( $linea ) {
		return '' !== trim( $linea );
	} ) );

	if ( empty( $lineas ) ) {
		$resultado[ 'errores' ][ 0 ] = __( 'The file is empty.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' );

		return $resultado;
	}

	// Separador: el que más aparece en la primera línea; en caso de empate, punto y coma.
	$separador = ';';
	$maximo    = substr_count( $lineas[ 0 ], ';' );
	foreach ( [ ',', "\t" ] as $candidato ) {
		if ( substr_count( $lineas[ 0 ], $candidato ) > $maximo ) {
			$separador = $candidato;
			$maximo    = substr_count( $lineas[ 0 ], $candidato );
		}
	}

	// Cabecera opcional, en inglés o en español; sin ella, el orden es el de exportación.
	$alias   = [
		'weight' => 0, 'peso' => 0,
		'cost' => 1, 'coste' => 1, 'precio' => 1, 'importe' => 1, 'price' => 1,
		'shipping_class' => 2, 'class' => 2, 'clase' => 2, 'clase_de_envio' => 2,
		'dimensions' => 3, 'medidas' => 3, 'dimensiones' => 3,
	];
	$orden   = [ 0, 1, 2, 3 ];
	$primera = array_map( function( $celda ) {
		return str_replace( [ ' ', '-' ], '_', strtolower( trim( $celda ) ) );
	}, str_getcsv( $lineas[ 0 ], $separador, '"', '' ) );
	$inicio  = 0;
	if ( isset( $alias[ $primera[ 0 ] ] ) ) {
		$orden = [];
		foreach ( $primera as $posicion => $nombre ) {
			if ( ! isset( $alias[ $nombre ] ) ) {
				// translators: %s is a column name.
				$resultado[ 'errores' ][ 1 ] = sprintf( __( 'Unknown column «%s». Use weight, cost, shipping_class and dimensions.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), $nombre );

				return $resultado;
			}
			$orden[ $posicion ] = $alias[ $nombre ];
		}
		$inicio = 1;
	}

	$numero      = '\d+(?:\.\d+)?';
	$validas     = array_merge( (array) $clases, [ 'todas', 'sin-clase' ] );
	$lineas_rate = [];
	for ( $i = $inicio, $total = count( $lineas ); $i < $total; $i++ ) {
		$fila   = $i + 1;
		$celdas = str_getcsv( $lineas[ $i ], $separador, '"', '' );
		$valor  = [ '', '', '', '' ];
		foreach ( $celdas as $posicion => $celda ) {
			if ( ! isset( $orden[ $posicion ] ) ) {
				if ( '' !== trim( $celda ) ) {
					$resultado[ 'errores' ][ $fila ] = __( 'Too many columns.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' );
				}
				continue;
			}
			$valor[ $orden[ $posicion ] ] = preg_replace( '/\s+/', '', ltrim( trim( $celda ), "'" ) );
		}
		if ( isset( $resultado[ 'errores' ][ $fila ] ) ) {
			continue;
		}

		list( $peso, $coste, $clase, $medidas ) = $valor;
		$peso    = str_replace( ',', '.', $peso );
		$coste   = str_replace( ',', '.', $coste );
		$medidas = strtolower( str_replace( ',', '.', $medidas ) );

		$repetitiva = (bool) preg_match( '/^' . $numero . '\+' . $numero . '(?:-\d+)?$/', $peso );
		$error      = '';
		if ( '' === $peso && '' === $medidas ) {
			$error = __( 'A weight or some dimensions are required.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' );
		} elseif ( '' !== $peso && ! $repetitiva && ! preg_match( '/^' . $numero . '$/', $peso ) && ! preg_match( '/^' . $numero . '-' . $numero . '$/', $peso ) ) {
			// translators: %s is the value found in the file.
			$error = sprintf( __( 'Invalid weight «%s». Use a maximum (10), a range (5-10) or a repetitive rate (10+5 or 10+5-20).', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), $peso );
		} elseif ( '' === $coste ) {
			$error = __( 'The cost is required.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' );
		} elseif ( $repetitiva && ! preg_match( '/^' . $numero . '\+' . $numero . '$/', $coste ) ) {
			// translators: %s is the value found in the file.
			$error = sprintf( __( 'Invalid cost «%s». A repetitive rate needs a cost with its step, such as 5+2.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), $coste );
		} elseif ( ! $repetitiva && ! preg_match( '/^' . $numero . '$/', $coste ) ) {
			// translators: %s is the value found in the file.
			$error = sprintf( __( 'Invalid cost «%s».', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), $coste );
		} elseif ( '' !== $medidas && ! apg_shipping_es_medida( $medidas ) ) {
			// translators: %s is the value found in the file.
			$error = sprintf( __( 'Invalid dimensions «%s». Use length x width x height, such as 30x20x10.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), $medidas );
		} elseif ( '' !== $clase && ! in_array( $clase, $validas, true ) ) {
			// translators: %1$s is the value found in the file, %2$s is a list of valid shipping class slugs.
			$error = sprintf( __( 'Unknown shipping class «%1$s». Use one of these slugs: %2$s.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), $clase, implode( ', ', $validas ) );
		}

		if ( '' !== $error ) {
			$resultado[ 'errores' ][ $fila ] = $error;
			continue;
		}

		// El orden de las partes es el que espera el motor de cálculo.
		$partes = '' === $peso ? [ $medidas, $coste, $clase ] : [ $peso, $coste, $clase, $medidas ];
		while ( ! empty( $partes ) && '' === end( $partes ) ) {
			array_pop( $partes );
		}
		$lineas_rate[] = implode( '|', array_values( array_filter( $partes, 'strlen' ) ) );
	}

	if ( empty( $lineas_rate ) && empty( $resultado[ 'errores' ] ) ) {
		$resultado[ 'errores' ][ 0 ] = __( 'The file has no rates.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' );
	}

	if ( empty( $resultado[ 'errores' ] ) ) {
		$resultado[ 'tarifas' ] = implode( "\n", $lineas_rate );
		$resultado[ 'filas' ]   = count( $lineas_rate );
	}

	return $resultado;
}

/**
 * Recibe el CSV elegido en la pantalla del método y devuelve las tarifas validadas o los errores.
 * No guarda nada: el resultado se carga en el campo de tarifas y se guarda con el resto del formulario.
 *
 * @return void
 */
function apg_shipping_importa_csv() {
	check_ajax_referer( 'apg_shipping_importa_csv', 'nonce' );
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( [ 'errores' => [ __( 'You are not allowed to do this.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) ] ], 403 );
	}

	// sanitize_textarea_field() conserva saltos de línea, tabuladores, comillas y separadores, que es todo
	// lo que lleva un CSV de tarifas; después se valida celda a celda en apg_shipping_csv_a_tarifas().
	$csv = isset( $_POST[ 'csv' ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ 'csv' ] ) ) : '';
	if ( strlen( $csv ) > MB_IN_BYTES ) {
		wp_send_json_error( [ 'errores' => [ __( 'The file is too large.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) ] ] );
	}

	$clases = [];
	foreach ( WC()->shipping()->get_shipping_classes() as $clase ) {
		$clases[] = $clase->slug;
	}

	$resultado = apg_shipping_csv_a_tarifas( $csv, $clases );
	$errores   = [];
	foreach ( $resultado[ 'errores' ] as $fila => $error ) {
		// translators: %1$d is the row number of the file, %2$s is the error.
		$errores[] = $fila ? sprintf( __( 'Row %1$d: %2$s', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), $fila, $error ) : $error;
	}

	if ( ! empty( $errores ) ) {
		wp_send_json_error( [ 'errores' => $errores ] );
	}

	wp_send_json_success(
		[
			'tarifas' => $resultado[ 'tarifas' ],
			// translators: %d is the number of shipping rates loaded.
			'mensaje' => sprintf( _n( '%d shipping rate loaded. Review it and save the changes to apply it.', '%d shipping rates loaded. Review them and save the changes to apply them.', $resultado[ 'filas' ], 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), $resultado[ 'filas' ] ),
		]
	);
}
add_action( 'wp_ajax_apg_shipping_importa_csv', 'apg_shipping_importa_csv' );

/**
 * Pinta, debajo de los ajustes del método, la importación y exportación de tarifas y las copias.
 *
 * @param int $instancia Identificador de la instancia.
 * @return void
 */
function apg_shipping_pinta_configuracion( $instancia ) {
	$instancia = absint( $instancia );
	if ( ! $instancia ) {
		return;
	}

	// El aviso sólo se enseña si la redirección viene firmada por apg_shipping_restaura_copia().
	$restaurada = '';
	if ( isset( $_GET[ 'apg_nonce' ] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET[ 'apg_nonce' ] ) ), 'apg_shipping_restaurada_' . $instancia ) ) {
		$restaurada = isset( $_GET[ 'apg_restaurada' ] ) ? sanitize_key( wp_unslash( $_GET[ 'apg_restaurada' ] ) ) : '';
	}
	if ( 'ok' === $restaurada ) {
		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The settings have been restored. What there was before is kept as a copy, in case you want to go back.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) . '</p></div>';
	} elseif ( 'error' === $restaurada ) {
		echo '<div class="notice notice-error inline"><p>' . esc_html__( 'That copy no longer exists.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) . '</p></div>';
	}

	$exportar = wp_nonce_url( admin_url( 'admin-post.php?action=apg_shipping_exporta_csv&instance_id=' . $instancia ), 'apg_shipping_csv_' . $instancia );
	?>
	<h3 class="wc-settings-sub-title" id="apg-shipping-csv"><?php esc_html_e( 'Shipping rates in CSV', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ); ?></h3>
	<p><?php esc_html_e( 'Export the saved rates to edit them in a spreadsheet, or import a file with the columns weight, cost, shipping_class and dimensions. If any row is wrong nothing changes; if all of them are right, they replace the rates above and are applied when you save the changes.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ); ?></p>
	<p>
		<a class="button" href="<?php echo esc_url( $exportar ); ?>"><?php esc_html_e( 'Export rates', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ); ?></a>
		<label class="screen-reader-text" for="apg-shipping-csv-fichero"><?php esc_html_e( 'CSV file', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ); ?></label>
		<input type="file" id="apg-shipping-csv-fichero" accept=".csv,text/csv,text/plain" />
		<button type="button" class="button" id="apg-shipping-csv-importar"><?php esc_html_e( 'Import rates', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ); ?></button>
	</p>
	<div id="apg-shipping-csv-informe" aria-live="polite"></div>

	<h3 class="wc-settings-sub-title" id="apg-shipping-copias"><?php esc_html_e( 'Settings backups', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ); ?></h3>
	<p><?php esc_html_e( 'A copy of the settings of this method is kept before every save and before every plugin update. Restoring one also keeps a copy of the current settings.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ); ?></p>
	<?php
	$copias = get_option( 'apg_shipping_copias', [] );
	$lista  = isset( $copias[ $instancia ] ) && is_array( $copias[ $instancia ] ) ? $copias[ $instancia ] : [];
	if ( empty( $lista ) ) {
		echo '<p><em>' . esc_html__( 'There are no backups yet.', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) . '</em></p>';

		return;
	}

	$motivos = [
		'guardado'      => __( 'Before saving', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ),
		'actualizacion' => __( 'Before a plugin update', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ),
		'restauracion'  => __( 'Before restoring a backup', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ),
	];
	echo '<table class="widefat striped apg-shipping-copias"><thead><tr>';
	echo '<th>' . esc_html__( 'Date', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) . '</th>';
	echo '<th>' . esc_html__( 'Copied', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) . '</th>';
	echo '<th>' . esc_html__( 'Rates', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) . '</th>';
	echo '<th></th></tr></thead><tbody>';
	foreach ( array_reverse( $lista, true ) as $indice => $copia ) {
		$restaurar = wp_nonce_url( admin_url( 'admin-post.php?action=apg_shipping_restaura&instance_id=' . $instancia . '&copia=' . $indice ), 'apg_shipping_restaura_' . $instancia );
		$motivo    = $motivos[ $copia[ 'motivo' ] ?? '' ] ?? '';
		if ( ! empty( $copia[ 'version' ] ) ) {
			$motivo .= ' (' . $copia[ 'version' ] . ')';
		}
		echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $copia[ 'fecha' ] ?? 0 ) ) ) . '</td>';
		echo '<td>' . esc_html( $motivo ) . '</td>';
		echo '<td>' . esc_html( number_format_i18n( apg_shipping_cuenta_tarifas( $copia[ 'ajustes' ][ 'tarifas' ] ?? '' ) ) ) . '</td>';
		echo '<td><a class="button button-small" href="' . esc_url( $restaurar ) . '">' . esc_html__( 'Restore', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ) . '</a></td></tr>';
	}
	echo '</tbody></table>';
}
