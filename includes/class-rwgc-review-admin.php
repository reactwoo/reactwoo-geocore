<?php
/**
 * Admin-only review invitation, using locally persisted eligibility.
 *
 * @package ReactWooGeoCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-rwgc-review-store.php';
require_once __DIR__ . '/class-rwgc-review-usage.php';

final class RWGC_Review_Admin {
	const ACTION = 'rwgc_review_response';
	const SCAN_TRANSIENT = 'rwgc_review_usage_scan_v1';
	const REVIEW_URL = 'https://wordpress.org/support/plugin/reactwoo-geocore/reviews/#new-post';
	const SUPPORT_URL = 'https://wordpress.org/support/plugin/reactwoo-geocore/';

	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_response' ) );
	}

	private static function allowed(): bool {
		return is_admin() && ! is_network_admin() && ! is_user_admin()
			&& ! wp_doing_ajax() && ! wp_doing_cron()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& current_user_can( 'manage_options' );
	}

	private static function nonce_action( int $prompt ): string {
		return self::ACTION . ':' . get_current_blog_id() . ':' . $prompt;
	}

	/**
	 * Called only from the existing Geo Core dashboard view. Discovery is
	 * bounded and never runs for visitors, the editor canvas, or REST.
	 */
	public static function render(): void {
		if ( ! self::allowed() ) {
			return;
		}
		$store = RWGC_Review_Store::for_current_site();
		$now = time();
		if ( ! $store->initialize( $now ) ) {
			return;
		}
		if ( $store->needs_evidence( $now ) && false === get_transient( self::SCAN_TRANSIENT ) ) {
			set_transient( self::SCAN_TRANSIENT, 1, DAY_IN_SECONDS );
			if ( RWGC_Review_Usage::discover() ) {
				$store->mark_first_use( $now );
			}
		}
		$prompt = $store->claim( get_current_user_id(), $now, true );
		if ( null === $prompt ) {
			return;
		}
		?>
		<section class="rwgc-card rwgc-review-card" aria-labelledby="rwgc-review-heading">
			<h2 id="rwgc-review-heading"><?php esc_html_e( 'Have you had a chance to use ReactWoo Geo Core?', 'reactwoo-geocore' ); ?></h2>
			<p><?php esc_html_e( 'Share your honest experience on WordPress.org. Your feedback helps other WordPress users and helps us improve.', 'reactwoo-geocore' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::nonce_action( $prompt ) ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<input type="hidden" name="rwgc_review_prompt" value="<?php echo esc_attr( (string) $prompt ); ?>" />
				<p class="rwgc-actions">
					<button class="button button-primary" type="submit" name="rwgc_review_choice" value="review"><?php esc_html_e( 'Leave a review', 'reactwoo-geocore' ); ?></button>
					<button class="button" type="submit" name="rwgc_review_choice" value="snooze"><?php esc_html_e( 'Remind me in 30 days', 'reactwoo-geocore' ); ?></button>
					<button class="button" type="submit" name="rwgc_review_choice" value="dismiss"><?php esc_html_e( "Don't ask again", 'reactwoo-geocore' ); ?></button>
				</p>
			</form>
			<p><a href="<?php echo esc_url( self::SUPPORT_URL ); ?>" rel="noreferrer"><?php esc_html_e( 'Get support', 'reactwoo-geocore' ); ?></a></p>
		</section>
		<?php
	}

	/** Dedicated POST handler; no arbitrary redirect target or review tracking. */
	public static function handle_response(): void {
		if ( ! self::allowed() || 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			wp_die( esc_html__( 'This action is not available.', 'reactwoo-geocore' ), '', array( 'response' => 403 ) );
		}
		$prompt_raw = isset( $_POST['rwgc_review_prompt'] ) && is_string( $_POST['rwgc_review_prompt'] )
			? sanitize_text_field( wp_unslash( $_POST['rwgc_review_prompt'] ) ) : '';
		$choice = isset( $_POST['rwgc_review_choice'] ) && is_string( $_POST['rwgc_review_choice'] )
			? sanitize_text_field( wp_unslash( $_POST['rwgc_review_choice'] ) ) : '';
		if ( ! preg_match( '/^[1-9][0-9]{0,10}$/D', $prompt_raw ) || ! in_array( $choice, array( 'review', 'snooze', 'dismiss' ), true ) ) {
			wp_die( esc_html__( 'Invalid review request.', 'reactwoo-geocore' ), '', array( 'response' => 400 ) );
		}
		$prompt = (int) $prompt_raw;
		check_admin_referer( self::nonce_action( $prompt ) );
		$store = RWGC_Review_Store::for_current_site();
		if ( ! $store->respond( get_current_user_id(), $choice, $prompt, time() ) ) {
			wp_die( esc_html__( 'Your review preference could not be saved, or this invitation has already been answered. Return to the dashboard and try again if the invitation is still available.', 'reactwoo-geocore' ), '', array( 'response' => 409, 'back_link' => true ) );
		}
		if ( 'review' === $choice ) {
			// User explicitly chose the constant WordPress.org URL; do not send
			// the administrator's originating URL, nonce or any query parameters.
			header( 'Referrer-Policy: no-referrer' );
			add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_review_host' ) );
			wp_safe_redirect( self::REVIEW_URL, 303 );
			exit;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=rwgc-dashboard' ), 303 );
		exit;
	}

	public static function allow_review_host( array $hosts ): array {
		$hosts[] = 'wordpress.org';
		return $hosts;
	}
}
