<?php
/**
 * WooCommerce → Settings → FatooraBridge.
 *
 * @package FatooraBridge\WooCommerce
 */

namespace FatooraBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Settings tab: connection, issuing, payment means, VAT mapping of tax classes, checkout fields.
 * WooCommerce verifies the settings nonce and capability before the save hook runs.
 */
final class SettingsPage {

	private const TAB            = 'fatoorabridge';
	private const TEST_ACTION    = 'fatoorabridge_test_connection';
	private const TEST_TRANSIENT = 'fatoorabridge_connection_test';

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'addTab' ), 50 );
		add_action( 'woocommerce_settings_tabs_' . self::TAB, array( $this, 'render' ) );
		add_action( 'woocommerce_update_options_' . self::TAB, array( $this, 'save' ) );
		add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'testConnection' ) );
	}

	/**
	 * Adds the tab.
	 *
	 * @param array<string, string> $tabs Tabs.
	 * @return array<string, string>
	 */
	public function addTab( $tabs ) {
		$tabs[ self::TAB ] = __( 'FatooraBridge', 'fatoorabridge-for-woocommerce' );

		return $tabs;
	}

	/**
	 * URL of the settings tab.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB );
	}

	/**
	 * Renders the tab.
	 */
	public function render(): void {
		$settings = new Settings();
		$values   = array_merge( Settings::defaults(), (array) get_option( Settings::OPTION, array() ) );
		$test     = get_transient( self::TEST_TRANSIENT );
		$means    = self::paymentMeansLabels();
		?>
		<h2><?php esc_html_e( 'Connection', 'fatoorabridge-for-woocommerce' ); ?></h2>
		<p><?php esc_html_e( 'Create an API key in the FatooraBridge dashboard (Developers → API keys). Use a test key until your test invoices pass.', 'fatoorabridge-for-woocommerce' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="fb_api_base_url"><?php esc_html_e( 'API URL', 'fatoorabridge-for-woocommerce' ); ?></label></th>
				<td><input type="url" class="regular-text code" id="fb_api_base_url" name="fb[api_base_url]" value="<?php echo esc_attr( (string) $values['api_base_url'] ); ?>" placeholder="https://" dir="ltr"></td>
			</tr>
			<tr>
				<th scope="row"><label for="fb_api_key"><?php esc_html_e( 'API key', 'fatoorabridge-for-woocommerce' ); ?></label></th>
				<td>
					<input type="password" class="regular-text code" id="fb_api_key" name="fb_api_key" value="" autocomplete="new-password" dir="ltr"
						placeholder="<?php echo esc_attr( null !== $settings->apiKey() ? __( 'Saved. Enter a new key to replace it.', 'fatoorabridge-for-woocommerce' ) : '' ); ?>">
					<p class="description"><?php esc_html_e( 'Stored encrypted with your site salts and never shown again.', 'fatoorabridge-for-woocommerce' ); ?></p>
					<?php if ( null !== $settings->apiKey() ) : ?>
						<label><input type="checkbox" name="fb_remove_key" value="1"> <?php esc_html_e( 'Remove the saved key', 'fatoorabridge-for-woocommerce' ); ?></label>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Status', 'fatoorabridge-for-woocommerce' ); ?></th>
				<td>
					<?php if ( $settings->isConnected() ) : ?>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::TEST_ACTION ), self::TEST_ACTION ) ); ?>"><?php esc_html_e( 'Test connection', 'fatoorabridge-for-woocommerce' ); ?></a>
					<?php else : ?>
						<span><?php esc_html_e( 'Not connected.', 'fatoorabridge-for-woocommerce' ); ?></span>
					<?php endif; ?>
					<?php if ( is_array( $test ) ) : ?>
						<p class="<?php echo esc_attr( $test['ok'] ? 'fb-ok' : 'fb-bad' ); ?>"><?php echo esc_html( (string) $test['message'] ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Issuing', 'fatoorabridge-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="fb_mode"><?php esc_html_e( 'Mode', 'fatoorabridge-for-woocommerce' ); ?></label></th>
				<td>
					<select id="fb_mode" name="fb[mode]">
						<option value="auto" <?php selected( $values['mode'], 'auto' ); ?>><?php esc_html_e( 'Automatic, when the order reaches a status below', 'fatoorabridge-for-woocommerce' ); ?></option>
						<option value="manual" <?php selected( $values['mode'], 'manual' ); ?>><?php esc_html_e( 'Manual, from the order screen', 'fatoorabridge-for-woocommerce' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Issue on status', 'fatoorabridge-for-woocommerce' ); ?></th>
				<td>
					<?php foreach ( wc_get_order_statuses() as $key => $label ) : ?>
						<?php $status = preg_replace( '/^wc-/', '', $key ); ?>
						<label style="display:inline-block;margin-inline-end:1em"><input type="checkbox" name="fb[trigger_statuses][]" value="<?php echo esc_attr( $status ); ?>" <?php checked( in_array( $status, $settings->triggerStatuses(), true ) ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="fb_number_prefix"><?php esc_html_e( 'Invoice number prefix', 'fatoorabridge-for-woocommerce' ); ?></label></th>
				<td><input type="text" id="fb_number_prefix" name="fb[number_prefix]" value="<?php echo esc_attr( (string) $values['number_prefix'] ); ?>" dir="ltr" maxlength="20"></td>
			</tr>
			<tr>
				<th scope="row"><label for="fb_credit_note_prefix"><?php esc_html_e( 'Credit note number prefix', 'fatoorabridge-for-woocommerce' ); ?></label></th>
				<td><input type="text" id="fb_credit_note_prefix" name="fb[credit_note_prefix]" value="<?php echo esc_attr( (string) $values['credit_note_prefix'] ); ?>" dir="ltr" maxlength="20"></td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Payment means', 'fatoorabridge-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="fb_default_payment_means"><?php esc_html_e( 'Default', 'fatoorabridge-for-woocommerce' ); ?></label></th>
				<td><?php $this->meansSelect( 'fb_default_payment_means', 'fb[default_payment_means]', (string) $values['default_payment_means'], $means ); ?></td>
			</tr>
			<?php foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( wp_strip_all_tags( $gateway->get_title() ) ); ?></th>
					<td><?php $this->meansSelect( 'fb_pm_' . $gateway->id, 'fb[payment_means][' . $gateway->id . ']', (string) ( $values['payment_means'][ $gateway->id ] ?? '' ), array( '' => __( 'Use the default', 'fatoorabridge-for-woocommerce' ) ) + $means ); ?></td>
				</tr>
			<?php endforeach; ?>
		</table>

		<h2><?php esc_html_e( 'VAT treatment of tax classes', 'fatoorabridge-for-woocommerce' ); ?></h2>
		<p><?php esc_html_e( 'Each WooCommerce tax class needs a VAT category. Zero-rated, exempt and out-of-scope categories need the VAT exemption reason code (VATEX-SA-…) that applies to your products; ask your tax advisor if unsure. Orders with an unmapped tax class are not sent.', 'fatoorabridge-for-woocommerce' ); ?></p>
		<table class="widefat striped" style="max-width:960px">
			<thead><tr>
				<th><?php esc_html_e( 'Tax class', 'fatoorabridge-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'VAT category', 'fatoorabridge-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Rate (%)', 'fatoorabridge-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Exemption reason code', 'fatoorabridge-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Exemption reason text', 'fatoorabridge-for-woocommerce' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( self::taxClasses() as $slug => $name ) : ?>
				<?php $row = (array) ( $values['tax_map'][ $slug ] ?? array() ); ?>
				<tr>
					<td><?php echo esc_html( $name ); ?></td>
					<td>
						<select name="fb[tax_map][<?php echo esc_attr( $slug ); ?>][category]">
							<option value=""><?php esc_html_e( 'Not mapped', 'fatoorabridge-for-woocommerce' ); ?></option>
							<?php foreach ( self::categoryLabels() as $code => $label ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $row['category'] ?? '', $code ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
					<td><input type="text" size="5" name="fb[tax_map][<?php echo esc_attr( $slug ); ?>][rate]" value="<?php echo esc_attr( (string) ( $row['rate'] ?? '' ) ); ?>" dir="ltr"></td>
					<td><input type="text" size="16" name="fb[tax_map][<?php echo esc_attr( $slug ); ?>][exemption_code]" value="<?php echo esc_attr( (string) ( $row['exemption_code'] ?? '' ) ); ?>" placeholder="VATEX-SA-…" dir="ltr"></td>
					<td><input type="text" class="regular-text" name="fb[tax_map][<?php echo esc_attr( $slug ); ?>][exemption_text]" value="<?php echo esc_attr( (string) ( $row['exemption_text'] ?? '' ) ); ?>"></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="fb_shipping_tax_class"><?php esc_html_e( 'Shipping uses the treatment of', 'fatoorabridge-for-woocommerce' ); ?></label></th>
				<td>
					<select id="fb_shipping_tax_class" name="fb[shipping_tax_class]">
						<?php foreach ( self::taxClasses() as $slug => $name ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( (string) $values['shipping_tax_class'], $slug ); ?>><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Checkout', 'fatoorabridge-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Business buyers', 'fatoorabridge-for-woocommerce' ); ?></th>
				<td>
					<label><input type="checkbox" name="fb[b2b_fields]" value="yes" <?php checked( $values['b2b_fields'], 'yes' ); ?>> <?php esc_html_e( 'Ask for the VAT number and national address at checkout (optional for shoppers). Orders with a VAT number get a standard tax invoice, the others a simplified one.', 'fatoorabridge-for-woocommerce' ); ?></label>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Saves the tab (nonce and capability checked by WooCommerce).
	 */
	public function save(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by WC_Admin_Settings::save().
		$input   = isset( $_POST['fb'] ) && is_array( $_POST['fb'] ) ? wp_unslash( $_POST['fb'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field below.
		$current = array_merge( Settings::defaults(), (array) get_option( Settings::OPTION, array() ) );
		$values  = self::sanitize( $input, $current );
		update_option( Settings::OPTION, $values, false );

		if ( ! empty( $_POST['fb_remove_key'] ) ) {
			delete_option( Settings::KEY_OPTION );
		}
		$key = isset( $_POST['fb_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['fb_api_key'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' !== $key ) {
			update_option( Settings::KEY_OPTION, ( new SecretBox() )->seal( $key ), false );
		}
		delete_transient( self::TEST_TRANSIENT );
	}

	/**
	 * Sanitizes submitted values; invalid entries keep the current value or are dropped.
	 *
	 * @param array<string, mixed> $input   Submitted values.
	 * @param array<string, mixed> $current Current values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input, array $current ): array {
		$url = esc_url_raw( trim( (string) ( $input['api_base_url'] ?? '' ) ), array( 'https', 'http' ) );
		// Plain HTTP only for a local API during development.
		if ( str_starts_with( $url, 'http://' ) && ! preg_match( '#^http://(localhost|127\.0\.0\.1)(:\d+)?(/|$)#', $url ) ) {
			$url = (string) $current['api_base_url'];
		}

		$prefix = static fn ( $value, string $fallback ) => preg_match( '/^[A-Za-z0-9][A-Za-z0-9\-_\/.#]{0,19}$/', (string) $value ) ? (string) $value : $fallback;
		$means  = static fn ( $value ) => in_array( (string) $value, Settings::PAYMENT_MEANS, true ) ? (string) $value : null;

		$paymentMeans = array();
		foreach ( (array) ( $input['payment_means'] ?? array() ) as $gateway => $code ) {
			if ( null !== $means( $code ) ) {
				$paymentMeans[ sanitize_key( (string) $gateway ) ] = (string) $code;
			}
		}

		$taxMap = array();
		foreach ( (array) ( $input['tax_map'] ?? array() ) as $slug => $row ) {
			$category = strtoupper( (string) ( $row['category'] ?? '' ) );
			if ( ! in_array( $category, Settings::VAT_CATEGORIES, true ) ) {
				continue;
			}
			$rate = preg_match( '/^\d{1,2}(\.\d{1,2})?$/', (string) ( $row['rate'] ?? '' ) ) ? (string) $row['rate'] : ( 'S' === $category ? '15' : '0' );
			if ( 'S' !== $category ) {
				$rate = '0';
			}
			$code = strtoupper( trim( (string) ( $row['exemption_code'] ?? '' ) ) );
			$taxMap[ sanitize_title( (string) $slug ) ] = array_filter(
				array(
					'category'       => $category,
					'rate'           => $rate,
					'exemption_code' => 'S' !== $category && preg_match( '/^[A-Z0-9-]{1,32}$/', $code ) ? $code : null,
					'exemption_text' => 'S' !== $category ? sanitize_text_field( (string) ( $row['exemption_text'] ?? '' ) ) : null,
				),
				static fn ( $value ) => null !== $value && '' !== $value
			);
		}

		$statuses = array_values( array_filter( array_map( 'sanitize_key', (array) ( $input['trigger_statuses'] ?? array() ) ) ) );

		return array(
			'api_base_url'          => untrailingslashit( $url ),
			'mode'                  => 'manual' === ( $input['mode'] ?? '' ) ? 'manual' : 'auto',
			'trigger_statuses'      => $statuses,
			'number_prefix'         => $prefix( $input['number_prefix'] ?? '', (string) $current['number_prefix'] ),
			'credit_note_prefix'    => $prefix( $input['credit_note_prefix'] ?? '', (string) $current['credit_note_prefix'] ),
			'default_payment_means' => $means( $input['default_payment_means'] ?? '' ) ?? (string) $current['default_payment_means'],
			'payment_means'         => $paymentMeans,
			'b2b_fields'            => 'yes' === ( $input['b2b_fields'] ?? '' ) ? 'yes' : 'no',
			'tax_map'               => $taxMap,
			'shipping_tax_class'    => sanitize_title( (string) ( $input['shipping_tax_class'] ?? '' ) ),
		);
	}

	/**
	 * Admin action: pings the API and keeps the result for the next page view.
	 */
	public function testConnection(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fatoorabridge-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::TEST_ACTION );

		$client = ApiClient::fromSettings( new Settings() );
		try {
			if ( null === $client ) {
				throw new ApiError( 0, 'NOT_CONNECTED', __( 'Enter the API URL and key first.', 'fatoorabridge-for-woocommerce' ) );
			}
			$ping   = $client->ping();
			$result = array(
				'ok'      => true,
				/* translators: %s: test or live */
				'message' => sprintf( __( 'Connected. This key issues documents in the %s environment.', 'fatoorabridge-for-woocommerce' ), 'live' === ( $ping['environment'] ?? '' ) ? __( 'live', 'fatoorabridge-for-woocommerce' ) : __( 'test', 'fatoorabridge-for-woocommerce' ) ),
			);
		} catch ( ApiError $e ) {
			$result = array(
				'ok'      => false,
				/* translators: 1: error code, 2: message */
				'message' => sprintf( __( 'Connection failed (%1$s): %2$s', 'fatoorabridge-for-woocommerce' ), $e->errorCode, $e->getMessage() ),
			);
		}
		set_transient( self::TEST_TRANSIENT, $result, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Tax classes: slug => name, the standard class first.
	 *
	 * @return array<string, string>
	 */
	private static function taxClasses(): array {
		$classes = array( '' => __( 'Standard', 'fatoorabridge-for-woocommerce' ) );
		foreach ( \WC_Tax::get_tax_classes() as $name ) {
			$classes[ sanitize_title( $name ) ] = $name;
		}

		return $classes;
	}

	/**
	 * VAT category labels.
	 *
	 * @return array<string, string>
	 */
	private static function categoryLabels(): array {
		return array(
			'S' => __( 'S: Standard rate', 'fatoorabridge-for-woocommerce' ),
			'Z' => __( 'Z: Zero rated', 'fatoorabridge-for-woocommerce' ),
			'E' => __( 'E: Exempt', 'fatoorabridge-for-woocommerce' ),
			'O' => __( 'O: Out of scope', 'fatoorabridge-for-woocommerce' ),
		);
	}

	/**
	 * Payment means labels (UNTDID 4461).
	 *
	 * @return array<string, string>
	 */
	private static function paymentMeansLabels(): array {
		return array(
			'10' => __( '10: Cash', 'fatoorabridge-for-woocommerce' ),
			'30' => __( '30: Credit transfer', 'fatoorabridge-for-woocommerce' ),
			'42' => __( '42: Payment to bank account', 'fatoorabridge-for-woocommerce' ),
			'48' => __( '48: Bank card', 'fatoorabridge-for-woocommerce' ),
			'1'  => __( '1: Not defined', 'fatoorabridge-for-woocommerce' ),
		);
	}

	/**
	 * Payment means select.
	 *
	 * @param string                $id      Element id.
	 * @param string                $name    Field name.
	 * @param string                $current Selected value.
	 * @param array<string, string> $options Options.
	 */
	private function meansSelect( string $id, string $name, string $current, array $options ): void {
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '" ' . selected( $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}
}
