/**
 * Importación de tarifas en CSV en la pantalla del método de envío.
 *
 * Lee el fichero en el navegador y lo manda a validar. Si alguna fila falla, sólo se enseña el
 * informe y el campo de tarifas no se toca; si todas valen, se cargan en el campo y se aplican
 * cuando se guardan los cambios, como cualquier otra edición.
 */
jQuery( function ( $ ) {
	var ajustes = window.apg_shipping_configuracion || {};
	var $informe = $( '#apg-shipping-csv-informe' );

	function informe( tipo, texto, lista ) {
		var $aviso = $( '<div class="notice inline" />' ).addClass( 'notice-' + tipo ).append( $( '<p />' ).text( texto ) );

		if ( lista && lista.length ) {
			var $ul = $( '<ul />' );
			$.each( lista, function ( i, linea ) {
				$ul.append( $( '<li />' ).text( linea ) );
			} );
			$aviso.append( $ul );
		}

		$informe.empty().append( $aviso );
	}

	$( '#apg-shipping-csv-importar' ).on( 'click', function () {
		var fichero = $( '#apg-shipping-csv-fichero' )[ 0 ];

		if ( ! fichero || ! fichero.files || ! fichero.files.length ) {
			informe( 'warning', ajustes.sin_csv );
			return;
		}

		var lector = new FileReader();
		lector.onerror = function () {
			informe( 'error', ajustes.fallo );
		};
		lector.onload = function () {
			$.post( ajustes.ajax_url, {
				action: 'apg_shipping_importa_csv',
				nonce: ajustes.nonce,
				csv: lector.result
			} ).done( function ( respuesta ) {
				if ( respuesta && respuesta.success ) {
					$( '#woocommerce_apg_shipping_tarifas' ).val( respuesta.data.tarifas ).trigger( 'change' );
					informe( 'success', respuesta.data.mensaje );
				} else {
					informe( 'error', ajustes.errores, respuesta && respuesta.data ? respuesta.data.errores : [] );
				}
			} ).fail( function ( xhr ) {
				var datos = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.errores : [];
				informe( 'error', ajustes.fallo, datos );
			} );
		};
		lector.readAsText( fichero.files[ 0 ] );
	} );
} );
