<?php
/**
 * Funciones auxiliares para el método de envío APG Shipping.
 *
 * Incluye utilidades para mostrar iconos, gestionar la caché, filtrar medios y zonas,
 * y obtener configuraciones relacionadas con el plugin y WooCommerce.
 *
 * Seguridad: Solo debe cargarse dentro del entorno de WordPress.
 *
 * @package WC-APG-Weight-Shipping
 * @subpackage Includes/Admin
 * @author Art Project Group
 */

// Igual no deberías poder abrirme.
defined( 'ABSPATH' ) || exit;

/**
 * Obtiene las pasarelas de pago activas sin depender de su disponibilidad en checkout.
 *
 * @return array<string, string>
 */
if ( ! function_exists( 'apg_shipping_dame_pasarelas_activas' ) ) {
function apg_shipping_dame_pasarelas_activas() {
    if ( ! function_exists( 'WC' ) ) {
        return [];
    }

    $payment_gateways = WC()->payment_gateways();
    if ( empty( $payment_gateways ) || ! is_object( $payment_gateways ) || ! method_exists( $payment_gateways, 'payment_gateways' ) ) {
        return [];
    }

    $gateways = $payment_gateways->payment_gateways();
    if ( empty( $gateways ) || ! is_array( $gateways ) ) {
        return [];
    }

    $medios_de_pago = [];
    foreach ( $gateways as $gateway ) {
        if ( ! is_object( $gateway ) || empty( $gateway->id ) ) {
            continue;
        }

        if ( isset( $gateway->enabled ) && 'yes' !== $gateway->enabled ) {
            continue;
        }

        $medios_de_pago[ $gateway->id ] = method_exists( $gateway, 'get_title' ) ? $gateway->get_title() : $gateway->id;
    }

    return $medios_de_pago;
}
}

/**
 * Devuelve el ancho y el alto del icono de un método de envío.
 *
 * Medir el icono obliga a descargarlo, así que el resultado se guarda por URL: una semana si se
 * pudo medir y una hora si no, para reintentarlo pronto. No depende del carrito, a diferencia
 * de la etiqueta, que lleva el precio y no se puede compartir entre clientes.
 *
 * @param string $icon_url URL del icono.
 * @return array{0: int, 1: int} Ancho y alto; 0 si no se conocen.
 */
if ( ! function_exists( 'apg_shipping_medidas_icono' ) ) {
function apg_shipping_medidas_icono( $icon_url ) {
    $cache_key = 'apg_shipping_medidas_icono_' . md5( $icon_url );
    $medidas   = get_transient( $cache_key );
    if ( is_array( $medidas ) && 2 === count( $medidas ) ) {
        return array_map( 'intval', $medidas );
    }

    $ancho = 0;
    $alto  = 0;
    require_once ABSPATH . 'wp-admin/includes/file.php'; // Asegura que download_url() existe.
    $icon_temp = download_url( $icon_url );
    if ( ! is_wp_error( $icon_temp ) ) {
        $size = wp_getimagesize( $icon_temp );
        if ( is_array( $size ) ) {
            $ancho = (int) $size[ 0 ];
            $alto  = (int) $size[ 1 ];
        }
        wp_delete_file( $icon_temp );
    }

    set_transient( $cache_key, [ $ancho, $alto ], ( $ancho && $alto ) ? WEEK_IN_SECONDS : HOUR_IN_SECONDS );

    return [ $ancho, $alto ];
}
}

/**
 * Genera la etiqueta personalizada para el método de envío, incluyendo icono, precio y tiempo de entrega.
 *
 * Utiliza la configuración del método (icono, posición, entrega). La etiqueta lleva el precio de ese carrito,
 * así que se construye cada vez; sólo se guardan en caché las medidas del icono, que exigen descargarlo.
 *
 * @param string        $etiqueta Etiqueta original del método de envío.
 * @param WC_Shipping_Rate $metodo Objeto del método de envío.
 * @return string Etiqueta final personalizada con icono, precio y datos extra.
 */
if ( ! function_exists( 'apg_shipping_icono' ) ) {
function apg_shipping_icono( $etiqueta, $metodo ) {
    // Previene errores.
    if ( ! isset( $metodo->instance_id ) || ! isset( $metodo->cost ) ) {
        return $etiqueta;
    }

    // Variables.
    $instance_id = $metodo->instance_id;

    // Obtiene configuración del método de envío.
    $opcion_bruta          = get_option( "woocommerce_apg_shipping_{$instance_id}_settings" );
    $apg_shipping_settings = is_array( $opcion_bruta ) ? $opcion_bruta : maybe_unserialize( $opcion_bruta );

    // Previene errores.
    if ( ! is_array( $apg_shipping_settings ) ) {
        return $etiqueta;
    }

    // Precio y título.
    $impuestos  = WC()->cart->get_tax_price_display_mode();
    if ( $impuestos === 'excl' ) {
        $precio = ( $metodo->get_shipping_tax() > 0 && WC()->cart->prices_include_tax ) ? wc_price( $metodo->cost ) . ' <small class="tax_label">' . WC()->countries->ex_tax_or_vat() . '</small>' : wc_price( $metodo->cost );
    } else {
        $precio = ( $metodo->get_shipping_tax() > 0 && ! WC()->cart->prices_include_tax ) ? wc_price( $metodo->cost + $metodo->get_shipping_tax() ) . ' <small class="tax_label">' . WC()->countries->inc_tax_or_vat() . '</small>' : wc_price( $metodo->cost + $metodo->get_shipping_tax() );
    }
    $titulo     = apply_filters( 'apg_shipping_label', $metodo->label, $metodo );

    // ¿Mostramos el icono?.
    $icon_url      = $apg_shipping_settings[ 'icono' ] ?? '';
    $mostrar_icono = $apg_shipping_settings[ 'muestra_icono' ] ?? '';

    // Construye el icono si aplica.
    $imagen = '';
    if ( ! empty( $icon_url ) && filter_var( $icon_url, FILTER_VALIDATE_URL ) && $mostrar_icono !== 'no' ) {
        list( $ancho, $alto ) = apg_shipping_medidas_icono( $icon_url );

        // Construye la etiqueta <img>.
        // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage -- Static plugin image
        $imagen = '<img class="apg_shipping_icon apg_icon" src="' . esc_url( $icon_url ) . '"';
        $imagen .= $ancho ? ' width="' . intval( $ancho ) . '"' : '';
        $imagen .= $alto  ? ' height="' . intval( $alto ) . '"' : '';
        $imagen .= ' style="display:inline;" />';
    }

    // Construye la etiqueta.
    if ( $imagen && $mostrar_icono === 'delante' ) {
        $nueva_etiqueta = $imagen . ' ' . $titulo . ': ' . $precio;
    } elseif ( $imagen && $mostrar_icono === 'detras' ) {
        $nueva_etiqueta = $titulo . ' ' . $imagen . ': ' . $precio;
    } elseif ( $imagen ) {
        $nueva_etiqueta = $imagen . ': ' . $precio;
    } else {
        $nueva_etiqueta = $titulo . ': ' . $precio;
    }

    // Tiempo de entrega.
    $texto_entrega  = '';
    if ( ! empty( $apg_shipping_settings[ 'entrega' ] ) ) {
		// translators: %s: estimated delivery time defined in shipping settings.
        $texto_entrega  = apply_filters( 'apg_shipping_delivery', true ) ? sprintf( __( 'Estimated delivery time: %s', 'woocommerce-apg-weight-and-postcodestatecountry-shipping' ), wp_kses_post( $apg_shipping_settings[ 'entrega' ] ) ) : wp_kses_post( $apg_shipping_settings[ 'entrega' ] );
        $nueva_etiqueta .= '<br /><small class="apg_shipping_delivery">' . $texto_entrega . '</small>';
    }

    $nueva_etiqueta	= apply_filters( 'apg_shipping_final_label', $nueva_etiqueta, $titulo, $precio, $imagen, $texto_entrega, $metodo );

    return $nueva_etiqueta;
}
}
if ( function_exists( 'apg_shipping_icono' ) ) {
    add_filter( 'woocommerce_cart_shipping_method_full_label', 'apg_shipping_icono', PHP_INT_MAX, 2 );
}
	
/**
 * Añade la clase principal del método de envío APG Shipping a los métodos disponibles de WooCommerce.
 *
 * @param array $metodos Array de métodos de envío disponibles.
 * @return array Métodos de envío actualizados.
 */
function apg_shipping_clases( $metodos ) {
    $metodos[ 'apg_shipping' ]  = 'WC_apg_shipping';

    return $metodos;
}
add_filter( 'woocommerce_shipping_methods', 'apg_shipping_clases', 0 );

/**
 * Filtra los métodos de pago disponibles según la configuración del método de envío.
 *
 * @param array $medios Métodos de pago disponibles.
 * @return array Métodos de pago filtrados.
 */
function apg_shipping_filtra_medios_de_pago( $medios ) {
    $apg_shipping_settings  = apg_shipping_dame_configuracion();

    if ( ! empty( $apg_shipping_settings[ 'pago' ] ) && 'todos' !== $apg_shipping_settings[ 'pago' ][ 0 ] ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Sólo lee la forma de pago que el cliente está eligiendo para decidir cuáles se ofrecen; el valor se compara con los ajustes del método y no se guarda.
        if ( isset( $_POST[ 'payment_method' ] ) && empty( $medios ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Sólo lee la forma de pago que el cliente está eligiendo para decidir cuáles se ofrecen; el valor se compara con los ajustes del método y no se guarda.
            $medios = [ sanitize_text_field( wp_unslash( $_POST[ 'payment_method' ] ) ) ];
        }
        foreach ( $medios as $nombre => $medio ) {
            if ( is_array( $apg_shipping_settings[ 'pago' ] ) ) {
                if ( ! in_array( $nombre, $apg_shipping_settings[ 'pago' ], true ) ) {
                    unset( $medios[ $nombre ] );
                }
            } else {
                if ( $nombre !== $apg_shipping_settings[ 'pago' ] ) {
                    unset( $medios[ $nombre ] );
                }
            }
        }
    }

    return $medios;
}
add_filter( 'woocommerce_available_payment_gateways', 'apg_shipping_filtra_medios_de_pago' );

/**
 * Recopila y cachea los métodos de pago y las zonas de envío disponibles en WooCommerce.
 *
 * Guarda en transients la información relevante para su reutilización.
 *
 * @return void
 */
function apg_shipping_toma_de_datos() {
    global $apg_shipping_collecting_data;
    global $apg_shipping_loading_shipping_methods;

    if ( ! empty( $apg_shipping_collecting_data ) ) {
        return;
    }
    $apg_shipping_collecting_data = true;

        // Obtiene los métodos de pago.
        try {
        $medios_de_pago = get_transient( 'apg_shipping_metodos_de_pago' );
        if ( empty( $apg_shipping_loading_shipping_methods ) && ( false === $medios_de_pago || ! is_array( $medios_de_pago ) || empty( $medios_de_pago ) ) ) {
            $medios_de_pago = apg_shipping_dame_pasarelas_activas();

            set_transient( 'apg_shipping_metodos_de_pago', $medios_de_pago, 30 * DAY_IN_SECONDS ); // Guarda la caché durante un mes.
        }

        // Obtiene las zonas de envío.
        $zonas_de_envio = get_transient( 'apg_shipping_zonas_de_envio' );
        if ( false === $zonas_de_envio ) {
            $zonas_de_envio = [];
            foreach ( WC_Shipping_Zones::get_zones() as $zona ) {
                $metodos    = [];
                foreach ( $zona[ 'shipping_methods' ] as $metodo ) {
                    $metodos[]      = [
                        'id'           => $metodo->id,
                        'instance_id'  => $metodo->instance_id,
                        'method_id'    => is_object( $metodo ) && method_exists( $metodo, 'get_method_id' ) && $metodo->get_method_id() ? $metodo->get_method_id() : ( isset( $metodo->id ) ? $metodo->id : '' ),
                        'title'        => isset( $metodo->instance_settings[ 'title' ] ) ? $metodo->instance_settings[ 'title' ] : $metodo->get_method_title(),
                    ];
                }

                $zonas_de_envio[]   = [
                    'id'               => $zona[ 'id' ],
                    'zone_name'        => $zona[ 'zone_name' ],
                    'shipping_methods' => $metodos,
                ];
            }

            set_transient( 'apg_shipping_zonas_de_envio', $zonas_de_envio, 30 * DAY_IN_SECONDS ); // Guarda la caché durante un mes.
        }
    } finally {
        $apg_shipping_collecting_data = false;
    }
}

/**
 * Ejecuta la actualización de métodos de pago y zonas de envío solo en los contextos adecuados (frontend o admin).
 *
 * @return void
 */
function apg_shipping_condicional_toma_de_datos() {
    // Ejecutar solo en frontend con carrito o checkout activo
    if ( ! is_admin() && ( is_cart() || is_checkout() || defined( 'WC_DOING_AJAX' ) ) ) {
        apg_shipping_toma_de_datos();
        return;
    }

    // Ejecutar también en el backend SOLO cuando estás en configuración de envío
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Sólo decide si se cargan los datos en la pantalla de ajustes del envío; no cambia nada ni da acceso a nada.
    if ( is_admin() && isset( $_GET[ 'page' ], $_GET[ 'tab' ], $_GET[ 'instance_id' ] ) && 'wc-settings' === sanitize_text_field( wp_unslash( $_GET[ 'page' ] ) ) && 'shipping' === sanitize_text_field( wp_unslash( $_GET[ 'tab' ] ) ) && absint( $_GET[ 'instance_id' ] ) ) {
        apg_shipping_toma_de_datos();
    }
}
add_action( 'init', 'apg_shipping_condicional_toma_de_datos', 5 );

/**
 * Filtra y gestiona los gastos de envío mostrados al usuario según las configuraciones avanzadas.
 *
 * @param array $envios Array de paquetes de envío de WooCommerce.
 * @return array Paquetes de envío filtrados.
 */
function apg_shipping_gestiona_envios( $envios ) {
    $id = [];

    if ( function_exists( 'WC' ) && WC()->session ) {
        $chosen = WC()->session->get( 'chosen_shipping_methods' );
        if ( ! empty( $chosen ) && isset( $chosen[ 0 ] ) ) {
            $id = explode( ':', $chosen[ 0 ] );
        }
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Sólo lee el método de envío que el cliente está eligiendo para saber qué ajustes aplicar; se compara con los métodos de este plugin y no se guarda.
    if ( empty( $id ) && isset( $_POST[ 'shipping_method' ][ 0 ] ) ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Sólo lee el método de envío que el cliente está eligiendo para saber qué ajustes aplicar; se compara con los métodos de este plugin y no se guarda.
        $id = explode( ':', sanitize_text_field( wp_unslash( $_POST[ 'shipping_method' ][ 0 ] ) ) );
    }

    // Sólo si el método elegido es de este plugin: con WC - APG Free Shipping activo, el suyo no se toca.
    if ( ! isset( $id[ 1 ] ) || 'apg_shipping' !== $id[ 0 ] ) {
        return $envios;
    }

    $opcion = get_option( 'woocommerce_apg_shipping_' . absint( $id[ 1 ] ) . '_settings' );
    $apg_shipping_settings = is_array( $opcion ) ? $opcion : maybe_unserialize( $opcion );
    
    if ( isset( $apg_shipping_settings[ 'envio' ] ) && is_array( $apg_shipping_settings[ 'envio' ] ) && ! empty( $apg_shipping_settings[ 'envio' ] ) ) {
        if ( isset( $envios[ 0 ][ 'rates' ] ) ) {
            foreach ( $envios[ 0 ][ 'rates' ] as $clave => $envio ) {
                foreach( $apg_shipping_settings[ 'envio' ] as $metodo ) {
                    if ( $metodo !== 'todos' ) {
                        if ( ( $metodo === 'ninguno' && $id[ 1 ] != $envio->instance_id ) || ( ! in_array( $envio->instance_id, $apg_shipping_settings[ 'envio' ] ) && $id[ 1 ] != $envio->instance_id ) ) {
                            unset( $envios[ 0 ][ 'rates' ][ $clave ] );
                        }
                    }
                }
            }
        }
    }

    return $envios;
}
add_filter( 'woocommerce_shipping_packages', 'apg_shipping_gestiona_envios', 20, 1 );
add_filter( 'woocommerce_cart_shipping_packages', 'apg_shipping_gestiona_envios', 20, 1 );

/**
 * Obtiene la configuración del método de envío seleccionado según el contexto actual.
 *
 * @return array Configuración del método de envío o array vacío si no está disponible.
 */
function apg_shipping_dame_configuracion() {
    $id = [];
    // Corrección propuesta por @rabbitshavefangs en https://wordpress.org/support/topic/problem-in-line-50-of-functiones-php/
    if ( isset( WC()->session ) && is_object( WC()->session ) ) {
        $chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );
        if ( ! empty( $chosen_shipping_methods ) && isset( $chosen_shipping_methods[ 0 ] ) ) {
            $id = explode( ":", $chosen_shipping_methods[ 0 ] );
        }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Sólo lee el método de envío que el cliente está eligiendo para saber qué ajustes aplicar; se compara con los métodos de este plugin y no se guarda.
    } elseif ( isset( $_POST[ 'shipping_method' ] ) && isset( $_POST[ 'shipping_method' ][ 0 ] ) ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Sólo lee el método de envío que el cliente está eligiendo para saber qué ajustes aplicar; se compara con los métodos de este plugin y no se guarda.
        $id = explode( ":", sanitize_text_field( wp_unslash( $_POST[ 'shipping_method' ][ 0 ] ) ?? '' ) );
    } else {
        return [];
    }
    
    // Sólo si el método elegido es de este plugin: con WC - APG Free Shipping activo, el suyo no se toca.
    if ( ! isset( $id[ 1 ] ) || 'apg_shipping' !== $id[ 0 ] ) {
        return [];
    }

    // El identificador procede de chosen_shipping_methods o del POST del checkout, ambos fijados por el cliente.
    $opcion                 = get_option( 'woocommerce_apg_shipping_' . absint( $id[ 1 ] ) . '_settings' );
    $apg_shipping_settings  = is_array( $opcion ) ? $opcion : maybe_unserialize( $opcion );

    return is_array( $apg_shipping_settings ) ? $apg_shipping_settings : [];
}

/**
 * Elimina la etiqueta que guardaban en caché las versiones anteriores a la 3.15.1 cuando se actualizan los ajustes.
 *
 * Hoy la etiqueta ya no se guarda (lleva el precio de cada carrito) y las medidas del icono se guardan por URL,
 * así que un icono nuevo no necesita borrar nada. Se mantiene para no dejar restos de la caché antigua.
 *
 * @param string $option    Nombre de la opción actualizada.
 * @param mixed  $old_value Valor antiguo.
 * @param mixed  $value     Valor nuevo.
 * @return void
 */
function apg_shipping_borra_cache_icono_dinamico( $option, $old_value, $value ) {
	if ( strpos( $option, 'woocommerce_apg_shipping_' ) === 0 && strpos( $option, '_settings' ) !== false ) {
		// Extrae el instance_id desde la opción.
		if ( preg_match( '/woocommerce_apg_shipping_(\d+)_settings/', $option, $matches ) ) {
			$instance_id = $matches[ 1 ];
			$cache_key   = "apg_shipping_icono_{$instance_id}";
			delete_transient( $cache_key );
		}
	}
}
add_action( 'updated_option', 'apg_shipping_borra_cache_icono_dinamico', 10, 3 );

/**
 * Elimina la caché de taxonomías de producto (categoría o etiqueta) cuando se editan o eliminan términos.
 *
 * @param int    $term_id   ID del término.
 * @param int    $tt_id     Term taxonomy ID.
 * @param string $taxonomy  Nombre de la taxonomía.
 * @return void
 */
function apg_shipping_borra_cache_taxonomias_producto( $term_id, $tt_id, $taxonomy ) {
	if ( in_array( $taxonomy, [ 'product_cat', 'product_tag' ], true ) ) {
		delete_transient( 'apg_shipping_' . $taxonomy );
	} elseif ( 0 === strpos( (string) $taxonomy, 'pa_' ) ) {
		// Los valores (términos) de un atributo forman parte de la caché de atributos.
		delete_transient( 'apg_shipping_atributos' );
	}
}
add_action( 'created_term', 'apg_shipping_borra_cache_taxonomias_producto', 10, 3 );
add_action( 'edited_term', 'apg_shipping_borra_cache_taxonomias_producto', 10, 3 );
add_action( 'delete_term', 'apg_shipping_borra_cache_taxonomias_producto', 10, 3 );

/**
 * Elimina la caché de clases de envío cuando se guardan o eliminan clases.
 *
 * @return void
 */
function apg_shipping_borra_cache_clases_envio() {
	delete_transient( 'apg_shipping_clases_envio' );
}
add_action( 'woocommerce_shipping_classes_save_class', 'apg_shipping_borra_cache_clases_envio' );
add_action( 'woocommerce_shipping_classes_delete_class', 'apg_shipping_borra_cache_clases_envio' );

/**
 * Elimina la caché de roles de usuario cuando se actualiza el perfil o se registra un nuevo usuario.
 *
 * @return void
 */
function apg_shipping_borra_cache_roles_usuario() {
	delete_transient( 'apg_shipping_roles_usuario' );
}
add_action( 'profile_update', 'apg_shipping_borra_cache_roles_usuario' );
add_action( 'user_register', 'apg_shipping_borra_cache_roles_usuario' );
// Los roles se suelen registrar o eliminar al activar/desactivar plugins.
add_action( 'activated_plugin', 'apg_shipping_borra_cache_roles_usuario' );
add_action( 'deactivated_plugin', 'apg_shipping_borra_cache_roles_usuario' );

/**
 * Elimina la caché de métodos de pago cuando se actualiza el orden o la configuración de pasarelas.
 *
 * @return void
 */
function apg_shipping_borra_cache_metodos_pago() {
	delete_transient( 'apg_shipping_metodos_de_pago' );
}
add_action( 'update_option_woocommerce_gateway_order', 'apg_shipping_borra_cache_metodos_pago' );
add_action( 'woocommerce_update_options_payment_gateways', 'apg_shipping_borra_cache_metodos_pago' );

/**
 * Elimina la caché de envíos: la lista global de zonas, la lista de métodos de cada
 * instancia y la wp_cache de zona por instancia.
 *
 * Se recorren los instance_id reales de la tabla de métodos de zona en lugar de
 * wp_load_alloptions(), que no contiene los transients con expiración (autoload «no»)
 * ni los almacenados en un object cache persistente.
 *
 * @return void
 */
function apg_shipping_borra_cache_envios() {
	global $wpdb;

	delete_transient( 'apg_shipping_zonas_de_envio' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No existe una función alternativa en WooCommerce
	$instancias = $wpdb->get_col( "SELECT instance_id FROM {$wpdb->prefix}woocommerce_shipping_zone_methods;" );

	if ( ! empty( $instancias ) ) {
		foreach ( $instancias as $instancia ) {
			$instancia = absint( $instancia );
			delete_transient( 'apg_shipping_metodos_envio_' . $instancia );
			wp_cache_delete( 'apg_zone_' . $instancia, 'apg_shipping' );
			wp_cache_delete( 'apg_shipping_metodo_' . $instancia, 'apg_shipping' );
		}
	}
}
add_action( 'woocommerce_update_options_shipping', 'apg_shipping_borra_cache_envios' );
add_action( 'woocommerce_shipping_zone_method_added', 'apg_shipping_borra_cache_envios' );
add_action( 'woocommerce_shipping_zone_method_deleted', 'apg_shipping_borra_cache_envios' );
add_action( 'woocommerce_shipping_zone_method_status_toggled', 'apg_shipping_borra_cache_envios' );
add_action( 'woocommerce_delete_shipping_zone', 'apg_shipping_borra_cache_envios' );

/**
 * Elimina la caché de atributos de producto cuando se añade, actualiza o elimina un atributo.
 *
 * @return void
 */
function apg_shipping_borra_cache_atributos() {
	delete_transient( 'apg_shipping_atributos' );
}
add_action( 'woocommerce_attribute_added', 'apg_shipping_borra_cache_atributos', 10 );
add_action( 'woocommerce_attribute_updated', 'apg_shipping_borra_cache_atributos', 10 );
add_action( 'woocommerce_attribute_deleted', 'apg_shipping_borra_cache_atributos', 10 );
add_action( 'woocommerce_attribute_deleted', 'apg_shipping_borra_cache_atributos', 10 );

/**
 * Envía una respuesta JSON y termina la ejecución.
 *
 * @param mixed $data        Datos a serializar como JSON.
 * @param int   $status_code Código HTTP a devolver. Por defecto 200.
 *
 * @return void
 */
function apg_shipping_ajax_json( $data, $status_code = 200 ) {
	if ( ! headers_sent() ) {
		status_header( $status_code );
		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
	}

	echo wp_json_encode( $data );
	wp_die();
}

/**
 * Endpoint AJAX para búsquedas paginadas de términos en selects grandes.
 *
 * Fuentes soportadas vía `$_GET['source']`:
 * - 'categories'  → taxonomy: product_cat
 * - 'tags'        → taxonomy: product_tag
 * - 'classes'     → taxonomy: product_shipping_class
 * - 'attributes'  → todas las taxonomías de atributos (wc_get_attribute_taxonomy_names)
 *
 * @return void
 */
function apg_shipping_ajax_search_terms() {
	check_ajax_referer( 'apg_ajax_terms', 'nonce' );
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		apg_shipping_ajax_json( [ 'results' => [] ], 403 );
	}

	$source = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '';
	$q      = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
	$page   = isset( $_GET['page'] ) ? max( 1, absint( $_GET['page'] ) ) : 1;
	$per    = 50;
	$args   = [
		'hide_empty' => false,
		'search'     => $q,
		'number'     => $per,
		'offset'     => ( $page - 1 ) * $per,
		'orderby'    => 'name',
		'order'      => 'ASC',
	];

	$taxonomies = [];
	switch ( $source ) {
		case 'categories':
			$taxonomies = [ 'product_cat' ];
			break;
		case 'tags':
			$taxonomies = [ 'product_tag' ];
			break;
		case 'classes':
			$taxonomies = [ 'product_shipping_class' ];
			break;
		case 'attributes':
			$taxonomies = function_exists( 'wc_get_attribute_taxonomy_names' ) ? wc_get_attribute_taxonomy_names() : [];
			break;
		default:
			apg_shipping_ajax_json( [ 'results' => [] ] );
	}

	$terms = get_terms( [ 'taxonomy' => $taxonomies ] + $args );
	if ( is_wp_error( $terms ) ) {
		apg_shipping_ajax_json( [ 'results' => [] ] );
	}

	$results = [];
	foreach ( $terms as $t ) {
		$results[] = [
			'id'   => (string) $t->term_id,
			'text' => $t->name . ( $t->taxonomy ? ' (' . $t->taxonomy . ')' : '' ),
		];
	}

	apg_shipping_ajax_json( [ 'results' => $results, 'pagination' => [ 'more' => count( $terms ) === $per ] ] );
}
add_action( 'wp_ajax_apg_shipping_search_terms', 'apg_shipping_ajax_search_terms' );
