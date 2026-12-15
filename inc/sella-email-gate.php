<?php
/**
 * An email address and a phone number before paying.
 *
 * A guest who heads for the checkout, from the cart drawer's "לתשלום" button
 * or any other link to it, stays where they are and a popup asks for an email
 * address. Given one, an order is opened at once, pending payment, under that
 * address, and the checkout opens with the address already in its email
 * field. So a shopper who leaves before paying is still on record with their
 * cart and their address, and the abandoned-cart email can reach them
 * (sella-abandoned-cart.php).
 *
 * "המשך לתשלום" asks for a phone number too, which goes on that order and in
 * the checkout's phone field. A box, unticked to begin with, asks for leave to
 * send news by email and SMS. Ticked, the order notes the consent and the
 * lead carries the phone number, which ActiveTrail takes as the mobile
 * (sella-activetrail.php). Unticked, the lead has the address alone, as
 * before: the number was given for the order, not for marketing.
 *
 * It is one order for the whole visit: as the cart changes the order follows,
 * and placing the order at the checkout fills in this same order rather than
 * opening a second.
 *
 * Nothing is verified, so no account is opened or logged into: an address
 * typed in proves nothing about who typed it. "המשך כאורח" goes on without
 * an address or a phone number at all.
 *
 * Signed-in customers never see the popup; the shop knows their address.
 *
 * @package HelloElementorChild
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The cookie that remembers a guest's choice beside the cart session.
 */
const SELLA_EG_COOKIE = 'sella_guest';

/**
 * The marketing consent box in the popup.
 */
const SELLA_EG_CONSENT_LABEL = 'אני רוצה לקבל במייל וב-SMS עדכונים על מבצעים, אירועים וספרים חדשים';

/**
 * Where a lead from the popup came from, by whether the shopper consented.
 * The leads list keeps one lead per address and source, so consenting after
 * an earlier visit without it still records a lead, with the phone number.
 */
const SELLA_EG_SOURCE         = 'פופאפ לפני תשלום';
const SELLA_EG_SOURCE_CONSENT = 'פופאפ לפני תשלום, אישר דיוור';

/**
 * Whether the popup is switched on, in the abandoned-cart settings.
 *
 * @return bool
 */
function sella_eg_enabled() {
	return function_exists( 'sella_ac_settings' ) ? ! empty( sella_ac_settings()['gate'] ) : true;
}

/* -------------------------------------------------------------------------
 * The guest's address
 * ---------------------------------------------------------------------- */

/**
 * The address a guest gave in the popup, kept in their cart session.
 *
 * @return string
 */
function sella_eg_guest_email() {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return '';
	}

	$email = (string) WC()->session->get( 'sella_guest_email', '' );

	if ( '' !== $email ) {
		return $email;
	}

	/*
	 * The checkout that opens straight after the popup can read the session
	 * before the popup's request has written it. The cookie set beside it has
	 * the address already.
	 */
	$cookie = sella_eg_guest_cookie();
	$email  = $cookie ? $cookie['email'] : '';

	if ( '' !== $email ) {
		if ( ! WC()->session->has_session() && ! headers_sent() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		WC()->session->set( 'sella_guest', true );
		WC()->session->set( 'sella_guest_email', $email );
	}

	return $email;
}

/**
 * The phone number a guest gave in the popup, from their cart session or, as
 * with the address, from the cookie beside it.
 *
 * @return string
 */
function sella_eg_guest_phone() {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return '';
	}

	$phone = (string) WC()->session->get( 'sella_guest_phone', '' );

	if ( '' !== $phone ) {
		return $phone;
	}

	$cookie = sella_eg_guest_cookie();

	return $cookie ? $cookie['phone'] : '';
}

/**
 * A typed phone number without its spaces and dashes, or '' when it is not a
 * number one can call. Landlines pass, as they do at the checkout. The
 * popup's script holds to the same rule.
 *
 * @param string $phone Typed number.
 * @return string
 */
function sella_eg_clean_phone( $phone ) {
	// A number copied from a contact card can carry invisible direction marks.
	$phone = (string) preg_replace( '/[\s\-.()\/\x{2010}-\x{2015}\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', (string) $phone );

	return preg_match( '/^\+?[0-9]{9,15}$/', $phone ) ? $phone : '';
}

/**
 * The signature on a guest cookie for an address and a phone number.
 *
 * @param string $email Address, or an empty string.
 * @param string $phone Phone number, or an empty string.
 * @return string
 */
function sella_eg_signature( $email, $phone = '' ) {
	return substr( hash_hmac( 'sha256', 'guest|' . $email . ( '' !== $phone ? '|' . $phone : '' ), wp_salt( 'auth' ) ), 0, 32 );
}

/**
 * Remember a guest's choice in the browser as well as in the session: the
 * address, the phone number if there is one, and a signature, so they cannot
 * be made up. An empty address is a guest who gave none.
 *
 * @param string $email Address, or an empty string.
 * @param string $phone Phone number, or an empty string.
 * @return void
 */
function sella_eg_remember_guest( $email, $phone = '' ) {
	if ( headers_sent() ) {
		return;
	}

	// Until the browser closes, like the cart session itself.
	wc_setcookie( SELLA_EG_COOKIE, rawurlencode( $email ) . ( '' !== $phone ? '|' . rawurlencode( $phone ) : '' ) . '|' . sella_eg_signature( $email, $phone ), 0, is_ssl(), true );
}

/**
 * The address and phone number a guest cookie vouches for, either of them
 * possibly empty, or null when there is no cookie or it does not check out.
 *
 * @return array{email: string, phone: string}|null
 */
function sella_eg_guest_cookie() {
	if ( empty( $_COOKIE[ SELLA_EG_COOKIE ] ) ) {
		return null;
	}

	// address|signature, or address|phone|signature.
	$parts = explode( '|', (string) wp_unslash( $_COOKIE[ SELLA_EG_COOKIE ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked against its signature below.

	if ( 2 !== count( $parts ) && 3 !== count( $parts ) ) {
		return null;
	}

	$signature = (string) array_pop( $parts );
	$email     = rawurldecode( $parts[0] );
	$phone     = rawurldecode( $parts[1] ?? '' );

	if ( ( '' !== $email && ! is_email( $email ) ) || ! hash_equals( sella_eg_signature( $email, $phone ), $signature ) ) {
		return null;
	}

	return [
		'email' => $email,
		'phone' => $phone,
	];
}

/**
 * Whether the shopper already went through the popup, with an address or without.
 *
 * The session says so. The cookie says so too, for when the session lost it:
 * two requests at once each write the whole session, and the one that
 * finished later can write it back without the choice.
 *
 * @return bool
 */
function sella_eg_is_guest() {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return false;
	}

	if ( (bool) WC()->session->get( 'sella_guest', false ) || '' !== sella_eg_guest_email() ) {
		return true;
	}

	if ( null === sella_eg_guest_cookie() ) {
		return false;
	}

	if ( ! WC()->session->has_session() && ! headers_sent() ) {
		WC()->session->set_customer_session_cookie( true );
	}

	WC()->session->set( 'sella_guest', true );

	return true;
}

/* -------------------------------------------------------------------------
 * The popup
 * ---------------------------------------------------------------------- */

/**
 * Whether this page carries the popup: every page but the checkout itself,
 * for a guest who has not been through it.
 *
 * A page the page cache stores has no cart and nobody signed in, so a stored
 * copy always belongs to a guest who would need it; the script asks the
 * server before opening it anyway.
 *
 * @return bool
 */
function sella_eg_popup_applies() {
	if ( ! sella_eg_enabled() || is_user_logged_in() || sella_eg_is_guest() || is_admin() ) {
		return false;
	}

	return ! is_checkout();
}

/**
 * The popup, waiting at the bottom of the page.
 *
 * @return void
 */
function sella_eg_render_popup() {
	if ( ! sella_eg_popup_applies() ) {
		return;
	}
	?>
	<div class="sella-eg" data-eg-modal hidden>
		<div class="sella-eg__backdrop" data-eg-close></div>
		<div class="sella-eg__panel" role="dialog" aria-modal="true" aria-labelledby="sella-eg-title">
			<button type="button" class="sella-eg__close" data-eg-close aria-label="סגירה">&times;</button>
			<div class="sella-eg__card" data-sella-eg>
				<h2 class="sella-eg__title" id="sella-eg-title">רגע לפני התשלום</h2>
				<p class="sella-eg__lead">לאיזו כתובת מייל לשלוח את אישור ההזמנה והעדכונים עליה?</p>

				<form class="sella-eg__form" data-eg-form novalidate>
					<label class="sella-eg__label" for="sella-eg-email">כתובת מייל</label>
					<input class="sella-eg__input" type="email" id="sella-eg-email" name="email" autocomplete="email" inputmode="email" dir="ltr" required>
					<label class="sella-eg__label sella-eg__label--next" for="sella-eg-phone">טלפון</label>
					<input class="sella-eg__input" type="tel" id="sella-eg-phone" name="phone" autocomplete="tel" inputmode="tel" dir="ltr" maxlength="25" required>
					<label class="sella-eg__consent">
						<input type="checkbox" name="consent" value="1">
						<span><?php echo esc_html( SELLA_EG_CONSENT_LABEL ); ?></span>
					</label>
					<button type="submit" class="sella-eg__submit">המשך לתשלום</button>
					<button type="button" class="sella-eg__guest" data-eg-guest>המשך כאורח</button>
				</form>

				<p class="sella-eg__message" data-eg-message role="alert" aria-live="polite"></p>
			</div>
		</div>
	</div>
	<?php
}
add_action( 'wp_footer', 'sella_eg_render_popup' );

/**
 * The popup's stylesheet and script, wherever it waits.
 *
 * @return void
 */
function sella_eg_assets() {
	if ( ! sella_eg_popup_applies() ) {
		return;
	}

	$uri = get_stylesheet_directory_uri();

	wp_enqueue_style( 'sella-email-gate', $uri . '/assets/css/sella-email-gate.css', [], HELLO_ELEMENTOR_CHILD_VERSION );
	wp_enqueue_script( 'sella-email-gate', $uri . '/assets/js/sella-email-gate.js', [], HELLO_ELEMENTOR_CHILD_VERSION, true );

	wp_localize_script(
		'sella-email-gate',
		'sellaEmailGate',
		[
			'endpoint' => WC_AJAX::get_endpoint( '%%endpoint%%' ),
			'nonce'    => wp_create_nonce( 'sella_eg' ),
			'redirect' => wc_get_checkout_url(),
			'strings'  => [
				'email'      => 'נא להזין כתובת מייל תקינה',
				'phoneEmpty' => 'נא להזין מספר טלפון',
				'phone'      => 'מספר הטלפון לא תקין. למשל: 050-1234567',
				'continuing' => 'ממשיכים לתשלום...',
				'error'      => 'משהו השתבש. נסו שוב בעוד רגע.',
			],
		]
	);
}
add_action( 'wp_enqueue_scripts', 'sella_eg_assets', 30 );

/**
 * A fresh nonce for the popup, and whether it is still needed.
 *
 * The page the popup sits on may be a stored copy, or older than the cart:
 * WooCommerce ties a guest's nonce to their cart session, so one printed
 * before the first item went in no longer passes once it has.
 *
 * @return void
 */
function sella_eg_ajax_state() {
	nocache_headers();

	wp_send_json_success(
		[
			'nonce'  => wp_create_nonce( 'sella_eg' ),
			'needed' => sella_eg_enabled() && ! is_user_logged_in() && ! sella_eg_is_guest(),
		]
	);
}
add_action( 'wc_ajax_sella_eg_state', 'sella_eg_ajax_state' );

/**
 * Send the shopper to the checkout as a guest, with an address or without.
 *
 * With an address, it goes in the checkout's email field and an order is
 * opened at once, pending payment, under it. A phone number goes on that order
 * and in the checkout's phone field, the latter without an address too.
 * "המשך לתשלום" (pay) must have one; "המשך כאורח" leaves out one that is no
 * number, and goes on.
 *
 * @return void
 */
function sella_eg_ajax_continue() {
	if ( ! check_ajax_referer( 'sella_eg', 'nonce', false ) ) {
		wp_send_json_error( [ 'message' => 'פג תוקף הדף. רעננו אותו ונסו שוב.' ], 403 );
	}

	if ( is_user_logged_in() ) {
		wp_send_json_success( [ 'redirect' => wc_get_checkout_url() ] );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
	$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
	$phone = isset( $_POST['phone'] ) ? sella_eg_clean_phone( sanitize_text_field( wp_unslash( $_POST['phone'] ) ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
	$consent = ! empty( $_POST['consent'] ) && '1' === $_POST['consent'];
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
	$pay = isset( $_POST['mode'] ) && 'pay' === $_POST['mode'];

	if ( ( $pay && '' === $email ) || ( '' !== $email && ! is_email( $email ) ) ) {
		wp_send_json_error( [ 'message' => 'נא להזין כתובת מייל תקינה' ], 400 );
	}

	if ( $pay && '' === $phone ) {
		wp_send_json_error( [ 'message' => 'נא להזין מספר טלפון תקין' ], 400 );
	}

	if ( ! WC()->session ) {
		wp_send_json_error( [ 'message' => 'משהו השתבש. נסו שוב בעוד רגע.' ], 500 );
	}

	// A guest's session lives only in memory until it is given a cookie.
	WC()->session->set_customer_session_cookie( true );
	WC()->session->set( 'sella_guest', true );
	sella_eg_remember_guest( $email, $phone );

	if ( $phone ) {
		WC()->session->set( 'sella_guest_phone', $phone );

		if ( WC()->customer ) {
			WC()->customer->set_billing_phone( $phone );
			WC()->customer->save();
		}
	}

	if ( $email ) {
		WC()->session->set( 'sella_guest_email', $email );

		if ( WC()->customer ) {
			WC()->customer->set_billing_email( $email );
			WC()->customer->save();
		}

		sella_eg_pending_order( $email, $phone, $consent );

		// In the leads list too (sella-leads.php), and from there to ActiveTrail.
		if ( function_exists( 'sella_leads_add' ) ) {
			$lead = [
				'type'   => 'checkout_email',
				'email'  => $email,
				'source' => $consent ? SELLA_EG_SOURCE_CONSENT : SELLA_EG_SOURCE,
			];

			if ( $consent ) {
				$lead['phone']  = $phone;
				$lead['fields'] = [ 'אישור דיוור' => 'כן' ];
			}

			sella_leads_add( $lead );
		}
	}

	/*
	 * WooCommerce writes the session when the request shuts down, which can be
	 * after the browser has the answer and has gone on to the checkout; that
	 * page then still saw a stranger. Write it now.
	 */
	WC()->session->save_data();

	wp_send_json_success( [ 'redirect' => wc_get_checkout_url() ] );
}
add_action( 'wc_ajax_sella_eg_continue', 'sella_eg_ajax_continue' );

/* -------------------------------------------------------------------------
 * The order kept for the session
 *
 * WooCommerce takes up an order awaiting payment only while the cart's hash
 * matches the one stored on it, and opens a new order otherwise. So before
 * each update, and before the checkout places the order, the stored hash is
 * set to the cart's, and WooCommerce rebuilds the same order from the cart.
 * ---------------------------------------------------------------------- */

/**
 * The order kept for this session, while it can still be paid and changed.
 *
 * @return WC_Order|null
 */
function sella_eg_session_order() {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return null;
	}

	$order = wc_get_order( (int) WC()->session->get( 'sella_pending_order', 0 ) );

	if ( ! $order || ! $order->get_meta( '_sella_pending_from_gate' ) || ! $order->has_status( [ 'pending', 'failed' ] ) ) {
		return null;
	}

	return $order;
}

/**
 * Write the cart into an order: WooCommerce's own checkout, run on the order
 * awaiting payment, with the hash set so it is taken up rather than replaced.
 *
 * A failure here costs only the record, so it never stops the shopper.
 *
 * @param array         $data  Fields for the order.
 * @param WC_Order|null $order The order to bring up to date, or null for a new one.
 * @return int Order ID, or 0.
 */
function sella_eg_write_order( $data, $order = null ) {
	if ( ! WC()->cart || WC()->cart->is_empty() ) {
		return 0;
	}

	try {
		WC()->cart->calculate_totals();

		if ( $order ) {
			$order->set_cart_hash( WC()->cart->get_cart_hash() );
			$order->save();
			WC()->session->set( 'order_awaiting_payment', $order->get_id() );
		}

		$order_id = WC()->checkout()->create_order( $data + [ 'payment_method' => '' ] );
	} catch ( Throwable $e ) {
		return 0;
	}

	return is_wp_error( $order_id ) ? 0 : (int) $order_id;
}

/**
 * Open the session's order under the shopper's address, or bring the one
 * already open up to date with it.
 *
 * @param string $email Address.
 * @param string $phone   Phone number, or an empty string to leave the order's as it is.
 * @param bool   $consent Whether the shopper consented to marketing; false leaves the order's as it is.
 * @return int Order ID, or 0.
 */
function sella_eg_pending_order( $email, $phone = '', $consent = false ) {
	$existing = sella_eg_session_order();
	$data     = [
		'billing_email'  => $email,
		'payment_method' => $existing ? $existing->get_payment_method() : '',
	];

	if ( '' !== $phone ) {
		$data['billing_phone'] = $phone;
	}

	$order_id = sella_eg_write_order( $data, $existing );

	$order = $order_id ? wc_get_order( $order_id ) : null;

	if ( ! $order ) {
		return 0;
	}

	if ( ! $existing ) {
		$order->update_meta_data( '_sella_pending_from_gate', 1 );
		$order->add_order_note( 'נפתחה כשהלקוח הזין מייל בחלון שלפני התשלום. ממתינה לתשלום: אם לא תושלם, הלקוח נטש את הקנייה.' );
		$order->save();
	}

	// Shown on the order screen as "תוכן שיווקי: אישר/ה" (sella-customer-fields.php).
	if ( $consent ) {
		$order->update_meta_data( '_sella_marketing_consent', 'yes' );
		$order->add_order_note( 'הלקוח אישר בחלון שלפני התשלום לקבל עדכונים במייל וב-SMS.' );
		$order->save();
	}

	WC()->session->set( 'order_awaiting_payment', $order->get_id() );
	WC()->session->set( 'sella_pending_order', $order->get_id() );

	return $order->get_id();
}

/**
 * Note that the cart changed, for the session's order to follow once the
 * request is done. Adding three items is one update, not three.
 *
 * @return void
 */
function sella_eg_cart_changed() {
	$GLOBALS['sella_eg_cart_changed'] = true;
}
add_action( 'woocommerce_add_to_cart', 'sella_eg_cart_changed' );
add_action( 'woocommerce_cart_item_removed', 'sella_eg_cart_changed' );
add_action( 'woocommerce_cart_item_restored', 'sella_eg_cart_changed' );
add_action( 'woocommerce_after_cart_item_quantity_update', 'sella_eg_cart_changed' );
add_action( 'woocommerce_applied_coupon', 'sella_eg_cart_changed' );
add_action( 'woocommerce_removed_coupon', 'sella_eg_cart_changed' );

/**
 * Bring the session's order up to date with the cart.
 *
 * At shutdown, ahead of WooCommerce writing the session. An emptied cart
 * leaves the order as it was, the record of what was nearly bought.
 *
 * @return void
 */
function sella_eg_sync_order() {
	if ( empty( $GLOBALS['sella_eg_cart_changed'] ) || is_user_logged_in() ) {
		return;
	}

	$GLOBALS['sella_eg_cart_changed'] = false;

	$order = sella_eg_session_order();

	if ( $order ) {
		sella_eg_write_order(
			[
				'billing_email'  => $order->get_billing_email(),
				'payment_method' => $order->get_payment_method(),
			],
			$order
		);
	}
}
add_action( 'shutdown', 'sella_eg_sync_order', 5 );

/**
 * Before the checkout places the order, point it at the session's order, so
 * whatever changed since, WooCommerce fills in that order and opens no other.
 *
 * Validation runs after the checkout has worked out the cart again from the
 * posted shipping choice and just before the order is placed, so the hash
 * taken here is the one WooCommerce compares.
 *
 * @return void
 */
function sella_eg_resume_order() {
	$order = sella_eg_session_order();

	if ( ! $order || ! WC()->cart ) {
		return;
	}

	$order->set_cart_hash( WC()->cart->get_cart_hash() );
	$order->save();

	WC()->session->set( 'order_awaiting_payment', $order->get_id() );
}
add_action( 'woocommerce_after_checkout_validation', 'sella_eg_resume_order', 999 );

/**
 * Should the checkout have opened another order all the same, bin the
 * session's one, so the shop does not see the same purchase twice.
 *
 * @param int $order_id The order the checkout placed.
 * @return void
 */
function sella_eg_drop_pending_order( $order_id ) {
	$pending = sella_eg_session_order();

	if ( ! $pending || (int) $order_id === $pending->get_id() ) {
		return;
	}

	WC()->session->set( 'sella_pending_order', null );
	$pending->delete( false );
}
add_action( 'woocommerce_checkout_order_processed', 'sella_eg_drop_pending_order' );

/* -------------------------------------------------------------------------
 * The checkout
 * ---------------------------------------------------------------------- */

/**
 * The guest's address and phone number in the checkout's fields, if they are
 * still empty. A number changed at the checkout since the popup comes first.
 *
 * @param mixed  $value Field value.
 * @param string $input Field name.
 * @return mixed
 */
function sella_eg_checkout_value( $value, $input ) {
	if ( 'billing_email' === $input && ! $value && ! is_user_logged_in() ) {
		$guest = sella_eg_guest_email();

		return $guest ? $guest : $value;
	}

	if ( 'billing_phone' === $input && ! $value && ! is_user_logged_in() && ! ( WC()->customer && WC()->customer->get_billing_phone() ) ) {
		$guest = sella_eg_guest_phone();

		return $guest ? $guest : $value;
	}

	return $value;
}
add_filter( 'woocommerce_checkout_get_value', 'sella_eg_checkout_value', 10, 2 );

/**
 * The order goes out with the guest's address if the field came back empty.
 *
 * @param array $data Posted data.
 * @return array
 */
function sella_eg_posted_email( $data ) {
	if ( ! is_user_logged_in() && empty( $data['billing_email'] ) && sella_eg_guest_email() ) {
		$data['billing_email'] = sella_eg_guest_email();
	}

	return $data;
}
add_filter( 'woocommerce_checkout_posted_data', 'sella_eg_posted_email' );
