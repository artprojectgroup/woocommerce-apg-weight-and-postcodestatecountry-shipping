<?php
/**
 * Librería común de exclusiones de WC - APG Weight Shipping y WC - APG Free Shipping.
 *
 * Decide si un usuario o un artículo del carrito queda fuera de un método de envío según sus roles,
 * categorías, etiquetas, atributos y clase de envío. Antes cada plugin llevaba su propia copia de
 * esta lógica y los arreglos se hacían sólo en uno de los dos; ahora los dos llevan esta misma lógica.
 *
 * Cada lista funciona en dos modos: «no» excluye lo que está en la lista y «yes» admite sólo lo que
 * está en ella. Qué hace cada plugin con un artículo excluido (descontarlo o quitar el método) sigue
 * siendo cosa de cada plugin.
 *
 * Los dos plugins pueden estar activos a la vez, así que cada uno lleva su propia copia con su propio
 * nombre de clase y nada compartido: ni clase, ni registro, ni caché. Actualizar uno nunca cambia el
 * código que ejecuta el otro.
 *
 * El original está en WC - APG Weight Shipping; tests/libreria-apg-envios/sincroniza.sh lo copia al
 * de envío gratis cambiándole el nombre. No se edita la copia. Si cambia algo, se sube VERSION.
 *
 * @package APG-Shipping-Libreria
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'APG_Shipping_Exclusiones', false ) ) {
	/**
	 * Comprobaciones de exclusión de los métodos de envío.
	 */
	final class APG_Shipping_Exclusiones {

		/**
		 * Versión de la librería.
		 */
		const VERSION = '1.0.0';

		/**
		 * Términos ya buscados por slug, para no repetir la consulta en cada línea del carrito.
		 *
		 * @var array
		 */
		private static $terminos_por_slug = [];

		/**
		 * Aplica el modo de una lista.
		 *
		 * @param bool   $coincide Si el usuario o el artículo está en la lista.
		 * @param string $tipo     «no» para excluir lo de la lista, «yes» para admitir sólo lo de la lista.
		 * @return bool True si queda fuera.
		 */
		public static function fuera_de_lista( $coincide, $tipo ) {
			return ( $coincide && 'no' === (string) $tipo ) || ( ! $coincide && 'yes' === (string) $tipo );
		}

		/**
		 * Comprueba si los roles del usuario lo dejan fuera.
		 *
		 * Un invitado cuenta como el rol «invitado». Un usuario puede tener varios roles: en modo
		 * exclusión basta con que uno esté en la lista para dejarlo fuera, y en modo «sólo estos
		 * roles» basta con que uno esté en la lista para admitirlo.
		 *
		 * @param array  $roles_usuario Roles del usuario actual.
		 * @param array  $lista         Roles de la lista.
		 * @param string $tipo          Modo de la lista.
		 * @return bool True si queda fuera.
		 */
		public static function excluido_por_rol( $roles_usuario, $lista, $tipo ) {
			if ( empty( $lista ) ) {
				return false;
			}

			$roles_usuario = (array) $roles_usuario;
			$lista         = (array) $lista;
			$coincide      = empty( $roles_usuario ) ? in_array( 'invitado', $lista ) : ! empty( array_intersect( $roles_usuario, $lista ) ); // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- Las listas guardadas mezclan cadenas y números.

			return self::fuera_de_lista( $coincide, $tipo );
		}

		/**
		 * Comprueba si las categorías o las etiquetas del artículo lo dejan fuera.
		 *
		 * Una variación no tiene categorías ni etiquetas propias: cuentan las de su producto.
		 *
		 * @param WC_Product $producto Producto del carrito.
		 * @param array      $lista    ID de las categorías o etiquetas de la lista.
		 * @param string     $tipo     Modo de la lista.
		 * @param string     $campo    «categorias» o «etiquetas».
		 * @return bool True si queda fuera.
		 */
		public static function excluido_por_terminos( $producto, $lista, $tipo, $campo ) {
			if ( empty( $lista ) ) {
				return false;
			}

			if ( $producto->is_type( 'variation' ) ) {
				$padre    = wc_get_product( $producto->get_parent_id() );
				$producto = $padre ? $padre : $producto;
			}
			$ids = ( 'etiquetas' === $campo ) ? $producto->get_tag_ids() : $producto->get_category_ids();

			return self::fuera_de_lista( ! empty( array_intersect( (array) $ids, (array) $lista ) ), $tipo );
		}

		/**
		 * Comprueba si los atributos del artículo lo dejan fuera.
		 *
		 * @param WC_Product $producto Producto del carrito.
		 * @param array      $valores  Datos de la línea del carrito.
		 * @param array      $lista    Lista de «taxonomía-slug».
		 * @param string     $tipo     Modo de la lista.
		 * @return bool True si queda fuera.
		 */
		public static function excluido_por_atributo( $producto, $valores, $lista, $tipo ) {
			if ( empty( $lista ) ) {
				return false;
			}

			return self::fuera_de_lista( self::tiene_atributo( $producto, $valores, $lista ), $tipo );
		}

		/**
		 * Comprueba si el artículo tiene alguno de los atributos de la lista.
		 *
		 * Cada entrada de la lista es «taxonomía-slug», y tanto la taxonomía (pa_tipo-de-bateria) como el
		 * slug pueden llevar guiones, así que se busca la taxonomía de atributo más larga que encaje en lugar
		 * de partir por el primer guion. En una variación decide el valor de la propia variación para sus
		 * atributos de variación (o el elegido en el carrito si la variación admite «cualquiera»), no todos
		 * los valores del producto padre; para el resto de atributos cuentan los términos del producto.
		 *
		 * En una tienda traducida con WPML o Polylang, la lista guarda el slug del idioma en que se
		 * configuró y el artículo del carrito trae el del idioma del cliente (rojo / red). Cuando los
		 * slugs no coinciden, se comparan los términos originales de los dos lados, en el idioma por
		 * defecto. Sin plugin de idiomas, esa segunda comparación no se hace.
		 *
		 * @param WC_Product $producto  Producto del carrito.
		 * @param array      $valores   Datos de la línea del carrito.
		 * @param array      $excluidos Lista de «taxonomía-slug».
		 * @return bool
		 */
		public static function tiene_atributo( $producto, $valores, $excluidos ) {
			$por_taxonomia = self::atributos_por_taxonomia( $excluidos );
			if ( empty( $por_taxonomia ) ) {
				return false;
			}

			$idioma       = self::idioma_por_defecto();
			$es_variacion = $producto->is_type( 'variation' );
			$id_producto  = $es_variacion ? $producto->get_parent_id() : $producto->get_id();
			$de_variacion = $es_variacion ? (array) $producto->get_attributes() : [];
			foreach ( $por_taxonomia as $taxonomia => $slugs ) {
				if ( $es_variacion && array_key_exists( $taxonomia, $de_variacion ) ) {
					$valor = (string) $de_variacion[ $taxonomia ];
					if ( '' === $valor && isset( $valores[ 'variation' ][ 'attribute_' . $taxonomia ] ) ) {
						$valor = (string) $valores[ 'variation' ][ 'attribute_' . $taxonomia ];
					}
					if ( '' === $valor ) {
						continue;
					}
					if ( in_array( $valor, $slugs, true ) ) {
						return true;
					}
					if ( $idioma && array_intersect( self::originales_por_slug( $taxonomia, [ $valor ], $idioma ), self::originales_por_slug( $taxonomia, $slugs, $idioma ) ) ) {
						return true;
					}

					continue;
				}

				$terminos = wc_get_product_terms( $id_producto, $taxonomia, [ 'fields' => 'slugs' ] );
				if ( is_wp_error( $terminos ) || empty( $terminos ) ) {
					continue;
				}
				if ( array_intersect( (array) $terminos, $slugs ) ) {
					return true;
				}
				if ( $idioma ) {
					$ids = wc_get_product_terms( $id_producto, $taxonomia, [ 'fields' => 'ids' ] );
					if ( ! is_wp_error( $ids ) && array_intersect( self::originales( $ids, $taxonomia, $idioma ), self::originales_por_slug( $taxonomia, $slugs, $idioma ) ) ) {
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Devuelve el contenedor si el artículo forma parte de un pack de YITH WooCommerce Product
		 * Bundles configurado como «envío único».
		 *
		 * YITH resuelve el envío de estos packs en el paquete de envío, donde sólo queda el contenedor.
		 * Pero los métodos recorren el carrito, donde los productos internos siguen presentes con su
		 * propia clase de envío (o sin ninguna) y con su propio peso y medidas, que no deben contarse.
		 *
		 * @param array $valores Datos de la línea del carrito.
		 * @return WC_Product|false Contenedor del pack, o false si no aplica.
		 */
		public static function pack_de_envio_unico( $valores ) {
			if ( empty( $valores[ 'bundled_by' ] ) || ! function_exists( 'WC' ) || is_null( WC()->cart ) ) {
				return false;
			}

			$carrito = WC()->cart->get_cart();
			$pack    = isset( $carrito[ $valores[ 'bundled_by' ] ][ 'data' ] ) ? $carrito[ $valores[ 'bundled_by' ] ][ 'data' ] : false;

			if ( ! $pack instanceof WC_Product || ! $pack->is_type( 'yith_bundle' ) ) {
				return false;
			}

			// «yes» = los artículos se envían individualmente: cada uno conserva su clase, peso y medidas.
			if ( 'yes' === $pack->get_meta( '_yith_wcpb_non_bundled_shipping' ) ) {
				return false;
			}

			return $pack;
		}

		/**
		 * Clase de envío efectiva del artículo: los productos internos de un pack heredan la del pack.
		 *
		 * @param WC_Product       $producto Producto del carrito.
		 * @param WC_Product|false $pack     Contenedor del pack, si lo hay.
		 * @return string Slug de la clase, o cadena vacía si no tiene.
		 */
		public static function clase_de_envio( $producto, $pack = false ) {
			return ( $pack && $pack->get_shipping_class() ) ? $pack->get_shipping_class() : $producto->get_shipping_class();
		}

		/**
		 * Modo «no»: la clase está en la lista, o la lista incluye «todas» y el artículo tiene clase.
		 *
		 * @param string $clase Slug de la clase de envío del artículo.
		 * @param array  $lista Clases de la lista.
		 * @return bool
		 */
		public static function clase_en_lista( $clase, $lista ) {
			$lista = (array) $lista;

			return in_array( $clase, $lista ) || ( in_array( 'todas', $lista ) && $clase ); // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- Igual que siempre: los slugs se comparan sin tipo.
		}

		/**
		 * Modo «yes»: la clase no está en la lista y la lista no incluye «todas».
		 *
		 * @param string $clase Slug de la clase de envío del artículo.
		 * @param array  $lista Clases de la lista.
		 * @return bool
		 */
		public static function clase_fuera_de_lista( $clase, $lista ) {
			$lista = (array) $lista;

			return ! in_array( $clase, $lista ) && ! in_array( 'todas', $lista ); // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- Igual que siempre: los slugs se comparan sin tipo.
		}

		/**
		 * Reparte la lista de atributos por taxonomía.
		 *
		 * @param array $excluidos Lista de «taxonomía-slug».
		 * @return array Taxonomía => slugs.
		 */
		private static function atributos_por_taxonomia( $excluidos ) {
			$taxonomias = function_exists( 'wc_get_attribute_taxonomy_names' ) ? (array) wc_get_attribute_taxonomy_names() : [];
			usort(
				$taxonomias,
				function ( $a, $b ) {
					return strlen( $b ) <=> strlen( $a );
				}
			);

			$por_taxonomia = [];
			foreach ( (array) $excluidos as $excluido ) {
				$excluido = trim( (string) $excluido );
				foreach ( $taxonomias as $taxonomia ) {
					if ( 0 === strpos( $excluido, $taxonomia . '-' ) ) {
						$slug = substr( $excluido, strlen( $taxonomia ) + 1 );
						if ( '' !== $slug ) {
							$por_taxonomia[ $taxonomia ][] = $slug;
						}
						continue 2;
					}
				}
				// Atributo que ya no existe: se reparte por el primer guion, como siempre.
				$partes = explode( '-', $excluido, 2 );
				if ( 2 === count( $partes ) && '' !== $partes[ 0 ] && '' !== $partes[ 1 ] ) {
					$por_taxonomia[ $partes[ 0 ] ][] = $partes[ 1 ];
				}
			}

			return $por_taxonomia;
		}

		/**
		 * Idioma por defecto de la tienda si hay un plugin de idiomas (WPML o Polylang, que también
		 * atiende los filtros de WPML), o cadena vacía si no lo hay.
		 *
		 * @return string
		 */
		private static function idioma_por_defecto() {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtro de WPML.
			$idioma = apply_filters( 'wpml_default_language', null );

			return is_string( $idioma ) ? $idioma : '';
		}

		/**
		 * Lleva cada término a su original en el idioma por defecto.
		 *
		 * @param array  $ids       ID de términos.
		 * @param string $taxonomia Taxonomía.
		 * @param string $idioma    Idioma por defecto.
		 * @return array ID originales.
		 */
		private static function originales( $ids, $taxonomia, $idioma ) {
			$originales = [];
			foreach ( (array) $ids as $id ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtro de WPML.
				$original     = apply_filters( 'wpml_object_id', (int) $id, $taxonomia, true, $idioma );
				$originales[] = $original ? (int) $original : (int) $id;
			}

			return array_unique( $originales );
		}

		/**
		 * Términos originales que corresponden a unos slugs, sea cual sea su idioma.
		 *
		 * Los dos plugins de idiomas filtran get_terms() por el idioma actual, y aquí hace falta buscar
		 * en todos: «lang» vacío lo desactiva en Polylang y «wpml_skip_filters» en WPML.
		 *
		 * @param string $taxonomia Taxonomía.
		 * @param array  $slugs     Slugs.
		 * @param string $idioma    Idioma por defecto.
		 * @return array ID originales.
		 */
		private static function originales_por_slug( $taxonomia, $slugs, $idioma ) {
			$ids = [];
			foreach ( (array) $slugs as $slug ) {
				$clave = $taxonomia . '|' . $slug;
				if ( ! isset( self::$terminos_por_slug[ $clave ] ) ) {
					$encontrados = get_terms(
						[
							'taxonomy'          => $taxonomia,
							'slug'              => $slug,
							'hide_empty'        => false,
							'fields'            => 'ids',
							'lang'              => '',
							'wpml_skip_filters' => true,
						]
					);

					self::$terminos_por_slug[ $clave ] = is_wp_error( $encontrados ) ? [] : array_map( 'intval', (array) $encontrados );
				}
				$ids = array_merge( $ids, self::$terminos_por_slug[ $clave ] );
			}

			return self::originales( $ids, $taxonomia, $idioma );
		}
	}
}
