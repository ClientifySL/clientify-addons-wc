<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

define( 'CLIENTIFY_CART_ABANDONMENT_TABLE', 'clientify_ca_cart_abandonment' );
/**
 * Cart abandonment tracking class.
 */
class Clientify_Helper {

	
	/**
	 * Member Variable
	 *
	 * @var object instance
	 */
	private static $instance;

	/**
	 *  Initiator
	 */
	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 *  Constructor function that initializes required actions and hooks.
	 */
	public function __construct() {
	}

	/**
	 * Dominios desde los que Clientify sirve el script de analítica: el actual y el de las
	 * tiendas conectadas con versiones anteriores.
	 */
	const ALLOWED_SCRIPT_HOSTS = array( 'static.clientify.com', 'apps.clientify.net' );

	/**
	 * Indica si la URL es un script de Clientify. El dominio se compara completo, no por
	 * fragmento, y solo se acepta https.
	 *
	 * @param  mixed $url URL del script.
	 * @return bool
	 */
	public static function is_allowed_script_url( $url ) {
		if ( ! is_string( $url ) || $url === '' ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		return 'https' === strtolower( $parts['scheme'] )
			&& in_array( strtolower( $parts['host'] ), self::ALLOWED_SCRIPT_HOSTS, true );
	}

	/**
	 * Indica si el cliente marcó la casilla de comunicaciones comerciales en el checkout.
	 *
	 * Sin marcar no equivale a una revocación, así que quien llama debe omitir el dato en vez
	 * de enviar 'revoke': Clientify borraría un consentimiento dado antes.
	 *
	 * @param  object $user_details other_fields deserializado del carrito.
	 * @return bool
	 */
	public static function has_cart_marketing_consent( $user_details ) {
		return isset( $user_details->wcf_marketing_consent ) && '1' === (string) $user_details->wcf_marketing_consent;
	}

	public static function parse_date_flexible( $date_str, $output_format = 'Y-m-d' ) {
		$formats = [
			'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s',
			'Y-m-d', 'Y/m/d',
			'd-m-Y', 'd/m/Y',
			'm-d-Y', 'm/d/Y',
		];
		foreach ( $formats as $fmt ) {
			$dt = DateTime::createFromFormat( $fmt, $date_str );
			if ( $dt !== false ) {
				return $dt->format( $output_format );
			}
		}
		$ts = strtotime( $date_str );
		return $ts !== false ? date( $output_format, $ts ) : date( $output_format );
	}

	/**
	 * Precio unitario y % de descuento de una línea de pedido tal como se cobró (CTF-3752).
	 *
	 * Sale de los importes guardados en la línea, no del catálogo: respeta el precio pagado
	 * (rebajas, precios por rol...) y la fiscalidad del pedido. Lleva el IVA de la línea, que
	 * es 0 si el pedido está exento, así que la suma de líneas cuadra con get_total().
	 *
	 * @param  WC_Order_Item_Product $order_item línea del pedido.
	 * @return array { price: precio unitario antes de descuentos, discount: % de descuento }
	 */
	public static function get_order_item_amounts( $order_item ) {
		$quantity = max( 1, (int) $order_item->get_quantity() );
		$subtotal = (float) $order_item->get_subtotal() + (float) $order_item->get_subtotal_tax();
		$total    = (float) $order_item->get_total() + (float) $order_item->get_total_tax();
		$discount = $subtotal > 0 ? ( ( $subtotal - $total ) * 100 ) / $subtotal : 0;

		return array(
			'price'    => round( $subtotal / $quantity, 2 ),
			'discount' => $discount > 0 ? round( $discount, 2 ) : 0,
		);
	}

	/**
	 * Envío del pedido con su IVA (CTF-3752): shipping_total viene siempre sin impuestos.
	 *
	 * @param  WC_Order $order pedido.
	 * @return float
	 */
	public static function get_order_shipping_total( $order ) {
		return round( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), 2 );
	}

	/**
	 * Dirección del contacto a partir de los datos guardados de un carrito abandonado.
	 *
	 * Cualquier campo puede faltar: los carritos guardados antes de la 1.1.5 no tienen
	 * wcf_billing_city ni wcf_billing_country, y el checkout puede no pedir envío.
	 * Se usa envío y, si falta, facturación (o al revés para calle, CP y provincia).
	 *
	 * @param  object $user_details other_fields deserializado del carrito.
	 * @return array  dirección con 'type' => 1 y solo los campos con valor.
	 */
	public static function get_abandoned_cart_address( $user_details ) {
		$field = function ( $name ) use ( $user_details ) {
			return isset( $user_details->$name ) && is_scalar( $user_details->$name ) ? trim( (string) $user_details->$name ) : '';
		};

		$address = array(
			'type'        => 1,
			'street'      => implode( ', ', array_filter( array( $field( 'wcf_billing_address_1' ), $field( 'wcf_billing_address_2' ) ) ) ),
			'city'        => $field( 'wcf_shipping_city' ) ?: $field( 'wcf_billing_city' ),
			'country'     => $field( 'wcf_shipping_country' ) ?: $field( 'wcf_billing_country' ),
			'postal_code' => $field( 'wcf_billing_postcode' ) ?: $field( 'wcf_shipping_postcode' ),
			'state'       => $field( 'wcf_billing_state' ) ?: $field( 'wcf_shipping_state' ),
		);

		return array_filter( $address, function ( $value ) {
			return $value !== '';
		} );
	}

	/**
	 * Get checkout url.
	 *
	 * @param  integer $post_id    post id.
	 * @param  string  $token_data token data.
	 * @return string
	 */
	public function get_checkout_url( $post_id, $token_data ) {

		$token        = $this->wcf_generate_token( (array) $token_data );
		$global_param = get_option( 'wcf_ca_global_param', false );
		$checkout_url = get_permalink( $post_id );

		$token_param  = array(
			'wcf_ac_token' => $token,
		);
		$checkout_url = add_query_arg( $token_param, $checkout_url );

		if ( ! empty( $global_param ) ) {

			$query_param  = array();
			$global_param = preg_split( "/[\f\r\n]+/", $global_param );

			foreach ( $global_param as $key => $param ) {

				$param_parts                            = explode( '=', $param );
				$query_param[ trim( $param_parts[0] ) ] = trim( $param_parts[1] );
			}
			$checkout_url = add_query_arg( $query_param, $checkout_url );
		}

		return esc_url( $checkout_url );
	}

	/**
	 *  Geberate the token for the given data.
	 *
	 * @param array $data data.
	 */
	public function wcf_generate_token( $data ) {
		return urlencode( base64_encode( http_build_query( $data ) ) );
	}

	/**
	 * Get the acceptable order statuses.
	 */
	public function get_acceptable_order_statuses() {

		$acceptable_order_statuses = get_option( 'wcf_ca_excludes_orders' );

		if ( is_array( $acceptable_order_statuses ) && ! empty( $acceptable_order_statuses ) ) {
			$acceptable_order_statuses = array_map( 'strtolower', $acceptable_order_statuses );
		}

		return $acceptable_order_statuses;
	}

	/**
	 * Generate comma separated products.
	 *
	 * @param string $cart_contents user cart details.
	 */
	public function get_comma_separated_products( $cart_contents ) {
		$cart_comma_string = '';
		if ( ! $cart_contents ) {
			return $cart_comma_string;
		}
		$cart_data = maybe_unserialize( $cart_contents );

		$cart_length = count( $cart_data );
		$index       = 0;
		foreach ( $cart_data as $key => $product ) {

			if ( ! isset( $product['product_id'] ) ) {
				continue;
			}

			$cart_product = wc_get_product( $product['product_id'] );

			if ( $cart_product ) {
				$cart_comma_string = $cart_comma_string . $cart_product->get_title();
				if ( ( $cart_length - 2 ) === $index ) {
					$cart_comma_string = $cart_comma_string . ' & ';
				} elseif ( ( $cart_length - 1 ) !== $index ) {
					$cart_comma_string = $cart_comma_string . ', ';
				}
				$index++;
			}
		}
		return $cart_comma_string;

	}

	/**
	 * Count abandoned carts
	 *
	 * @since 1.1.5
	 */
	// public function abandoned_cart_count() {
	// 	global $wpdb;
	// 	$cart_abandonment_table_name = $wpdb->prefix . CLIENTIFY_CART_ABANDONMENT_TABLE;
	// 	// Can't use placeholders for table/column names, it will be wrapped by a single quote (') instead of a backquote (`).
	// 	$total_items = $wpdb->get_var(
	// 		$wpdb->prepare( "SELECT COUNT(`id`) FROM {$cart_abandonment_table_name}  WHERE `order_status` = %s", WCF_CART_ABANDONED_ORDER ) //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// 	); // db call ok; no cache ok.
	// 	return $total_items;
	// }

		/**
		 * Get start and end date for given interval.
		 *
		 * @param  string $interval interval .
		 * @return array
		 */
	public function get_start_end_by_interval( $interval ) {

		if ( 'today' === $interval ) {
			$start_date = gmdate( 'Y-m-d' );
			$end_date   = gmdate( 'Y-m-d' );
		} else {

			$days = $interval;

			$start_date = gmdate( 'Y-m-d', strtotime( '-' . $days . ' days' ) );
			$end_date   = gmdate( 'Y-m-d' );
		}

		return array(
			'start' => $start_date,
			'end'   => $end_date,
		);
	}

	/**
	 * Get the checkout details for the user.
	 *
	 * @param string $wcf_session_id checkout page session id.
	 * @since 1.1.0
	 */
	public function get_checkout_details( $wcf_session_id ) {
		global $wpdb;
		$cart_abandonment_table = $wpdb->prefix . CLIENTIFY_CART_ABANDONMENT_TABLE;
		// Can't use placeholders for table/column names, it will be wrapped by a single quote (') instead of a backquote (`).
		$result = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$cart_abandonment_table} WHERE session_id = %s", $wcf_session_id ) //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		); // db call ok; no cache ok.
		return $result;
	}

	/**
	 * Fetch all the scheduled emails with templates for the specific session.
	 *
	 * @param string  $session_id session id.
	 * @param boolean $fetch_sent sfetch sent emails.
	 * @return array|object|null
	 */
	// public function fetch_scheduled_emails( $session_id, $fetch_sent = false ) {
	// 	global $wpdb;
	// 	$email_history_table  = $wpdb->prefix . CARTFLOWS_CA_EMAIL_HISTORY_TABLE;
	// 	$email_template_table = $wpdb->prefix . CARTFLOWS_CA_EMAIL_TEMPLATE_TABLE;
	// 	// Can't use placeholders for table/column names, it will be wrapped by a single quote (') instead of a backquote (`).
	// 	$query = $wpdb->prepare( "SELECT * FROM  {$email_history_table} as eht INNER JOIN {$email_template_table} as ett ON eht.template_id = ett.id WHERE ca_session_id = %s", sanitize_text_field( $session_id ) ); //phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// 	if ( $fetch_sent ) {
	// 		$query .= ' AND email_sent = 1';
	// 	}
	// 	// Query is prepared above.
	// 	$result = $wpdb->get_results(
	// 		$query //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	// 	);// db call ok; no cache ok.
	// 	return $result;
	// }

	/**
	 * Sanitize text field.
	 *
	 * @param string $key field key to sanitize.
	 * @param string $method method type.
	 */
	public function sanitize_text_filter( $key, $method = 'POST' ) {

		$sanitized_value = '';
		//phpcs:disable WordPress.Security.NonceVerification
		if ( 'POST' === $method && isset( $_POST[ $key ] ) ) {
			$sanitized_value = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		}

		if ( 'GET' === $method && isset( $_GET[ $key ] ) ) {
			$sanitized_value = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
		}
		//phpcs:enable WordPress.Security.NonceVerification
		return $sanitized_value;
	}

	/**
	 * Conditional file extentions.
	 *
	 * @return array
	 */
	public function get_js_file_ext() {

		return array(
			'folder'   => SCRIPT_DEBUG ? 'js' : 'min-js',
			'file_ext' => SCRIPT_DEBUG ? 'js' : 'min.js',
		);
	}

	/**
	 * Normalize a phone number for sending to the Clientify API.
	 *
	 * Trusts whatever the checkout phone widget already stored in
	 * billing_phone (e.g. intl-tel-input's E.164 value). Only cosmetic
	 * normalization is applied ("00" prefix -> "+"); the country/dial code
	 * is NEVER guessed from the billing address, since the phone's country
	 * and the billing address's country are not guaranteed to match
	 * (e.g. a customer billing to Spain with a Venezuelan phone number).
	 *
	 * @param  string $phone        Raw phone number.
	 * @param  string $country_code Unused, kept for call-site compatibility.
	 * @return string Normalized phone number.
	 */
	public static function normalize_phone( $phone, $country_code = '' ) {

		$phone = trim( (string) $phone );

		if ( '' === $phone ) {
			return $phone;
		}

		if ( 0 === strpos( $phone, '00' ) ) {
			return '+' . substr( $phone, 2 );
		}

		return $phone;
	}

	// Function to delete old logs	
	function delete_old_logs($params) {
		global$wpdb;
		$table_name = $wpdb->prefix . 'clientify_logs';
		
		if ($params['type_clean'] == 'days'){
			// Calculate the date 30 days ago
			$fecha_limite = date('Y-m-d H:i:s', strtotime('-30 days'));

			// Delete old records
			$resultado = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM $table_name WHERE timestamp < %s",
					$fecha_limite
				)
			);

		}
		elseif($params['type_clean'] == 'all'){
			// Delete all old records
			$resultado = $wpdb->query( "DELETE FROM $table_name" );
		}

		// Verificar si la operación fue exitosa
		if ($resultado === false) {
			// Error en la ejecución de la consulta
			return new WP_REST_Response([
				'message' => 'Error al eliminar los logs antiguos.',
			], 500); // 500 Internal Server Error
		} elseif ($resultado === 0) {
			// No se eliminaron registros porque no había logs antiguos
			return new WP_REST_Response([
				'message' => 'No se encontraron logs antiguos para eliminar.',
			], 404); // 404 Not Found
		} else {
			// Registros eliminados con éxito
			return new WP_REST_Response([
				'message' => 'Logs antiguos eliminados correctamente.',
				'deleted_rows' => $resultado,
			], 200); // 200 OK
		}

	}

	/**
	 * Delete abandoned carts.
	 *
	 * @param array $params 'type_clean' => 'days'|'all', 'days' => int (only used with 'days').
	 * @return WP_REST_Response
	 */
	function delete_abandoned_carts( $params ) {
		global $wpdb;
		$table_name = $wpdb->prefix . CLIENTIFY_CART_ABANDONMENT_TABLE;

		if ( $params['type_clean'] === 'days' ) {
			$days = isset( $params['days'] ) ? max( 1, (int) $params['days'] ) : 30;
			$fecha_limite = date( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

			$resultado = $wpdb->query(
				$wpdb->prepare( "DELETE FROM $table_name WHERE time < %s", $fecha_limite )
			);
		} elseif ( $params['type_clean'] === 'all' ) {
			$resultado = $wpdb->query( "DELETE FROM $table_name" );
		} else {
			return new WP_REST_Response( array( 'message' => 'Tipo de limpieza inválido.' ), 400 );
		}

		if ( $resultado === false ) {
			return new WP_REST_Response( array( 'message' => 'Error al eliminar los carritos abandonados.' ), 500 );
		} elseif ( $resultado === 0 ) {
			return new WP_REST_Response( array( 'message' => 'No se encontraron carritos para eliminar.', 'deleted_rows' => 0 ), 200 );
		}

		return new WP_REST_Response( array( 'message' => 'Carritos abandonados eliminados correctamente.', 'deleted_rows' => $resultado ), 200 );
	}

	/**
	 * Cantidad de carritos abandonados nuevos desde la última vez que el admin
	 * revisó la pestaña "Carritos Abandonados".
	 *
	 * @return int
	 */
	function count_new_abandoned_carts() {
		global $wpdb;
		$table_name  = $wpdb->prefix . CLIENTIFY_CART_ABANDONMENT_TABLE;
		$last_seen_id = (int) get_option( 'CLIENTIFY_ABANDONED_CARTS_LAST_SEEN_ID', 0 );

		if ( $wpdb->get_var( "SHOW TABLES LIKE '$table_name'" ) !== $table_name ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM $table_name WHERE id > %d", $last_seen_id )
		);
	}

	/**
	 * Marca como vistos todos los carritos abandonados existentes hasta ahora.
	 */
	function mark_abandoned_carts_as_seen() {
		global $wpdb;
		$table_name = $wpdb->prefix . CLIENTIFY_CART_ABANDONMENT_TABLE;
		$max_id     = (int) $wpdb->get_var( "SELECT MAX(id) FROM $table_name" );
		update_option( 'CLIENTIFY_ABANDONED_CARTS_LAST_SEEN_ID', $max_id );
	}

}

//Clientify_Helper::get_instance();
