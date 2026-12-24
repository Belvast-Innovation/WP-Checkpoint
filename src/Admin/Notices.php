<?php
/**
 * Storage notices shown on the plugin's own admin page.
 *
 * @package WPCheckpoint
 */

namespace WPCheckpoint\Admin;

use WPCheckpoint\Backups\BackupStore;
use WPCheckpoint\Backups\CompletenessText;
use WPCheckpoint\Jobs\JobRepository;
use WPCheckpoint\Restore\HeldCron;
use WPCheckpoint\Support\AutoUpdateHold;
use WPCheckpoint\Support\CloneClassifier;
use WPCheckpoint\Support\Directories;
use WPCheckpoint\Support\Guard;
use WPCheckpoint\Support\Protection;
use WPCheckpoint\Support\UninstallSetting;
use WPCheckpoint\Admin\ReclaimActions;

defined( 'ABSPATH' ) || exit;

/**
 * Warns about a detected clone, an exposed or unverified directory, or
 * unusable storage. These notices never leave the plugin page and can be
 * closed; the choice is remembered per user and per storage token. One
 * notice is shown on every admin page (everywhere()): that the latest
 * restore ended with the site put back as it was; its dismissal is
 * remembered per user and per failure of the job.
 */
final class Notices {

	const DISMISS_ACTION = 'wpcheckpoint_dismiss_notice';
	const NONCE_ACTION   = 'dismiss-notice';
	const USER_META      = 'wpcheckpoint_dismissed_notices';

	/**
	 * Storage directories.
	 *
	 * @var Directories
	 */
	private $directories;

	/**
	 * Constructor.
	 *
	 * @param Directories $directories Storage directories.
	 */
	public function __construct( Directories $directories ) {
		$this->directories = $directories;
	}

	/**
	 * Hook rendering and dismissal.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'all_admin_notices', array( $this, 'render' ) ); // Fires in the network admin too, unlike admin_notices.
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'dismiss' ) );
	}

	/**
	 * Notices for the current state, keyed by id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function notices(): array {
		$state   = $this->directories->state();
		$error   = $this->directories->last_error();
		$notices = array();

		if ( '' !== $error ) {
			$notices['storage_error'] = array(
				'type'        => 'error',
				'message'     => __( 'WP Checkpoint cannot use its storage directory, so backups cannot run.', 'wp-checkpoint' ) . ' ' . $error,
				'extra'       => '',
				'dismissible' => false,
			);
		}

		$question = $this->directories->identity_question();
		if ( null !== $question ) {
			$notices['site_identity'] = array(
				'type'        => 'warning',
				'message'     => 'claimed' === $question['kind']
					? __( 'Whether to continue with the original storage directory cannot be told: a request of this site took it over and stopped before recording that, and the WordPress directory has moved again since; a copy of this site made meanwhile would look the same. Only you can tell. Your answer is recorded with the time, and the same pair of directories is not asked about again.', 'wp-checkpoint' )
					: __( 'Whether this is the site that chose the storage directory cannot be told from the paths: one of the two WordPress directories below cannot be looked at from here. Only you can tell. Your answer is recorded with the time, and the same pair of directories is not asked about again.', 'wp-checkpoint' ),
				/* translators: 1: WordPress directory recorded before, 2: WordPress directory of this request */
				'extra'       => sprintf( __( "WordPress directory then: %1\$s\nWordPress directory now:  %2\$s", 'wp-checkpoint' ), $question['recorded'], $question['here'] ),
				'dismissible' => false,
				'question'    => $question['id'],
				'answers'     => array(
					array(
						Directories::ANSWER_COPY,
						__( 'This site is a copy, or was moved here', 'wp-checkpoint' ),
						'claimed' === $question['kind']
							? __( 'Keeps the new storage directory; the original one, and the jobs started with it, are left to the other copy.', 'wp-checkpoint' )
							: __( 'This site takes a storage token and directory of its own; the jobs started before are not run here.', 'wp-checkpoint' ),
					),
					array(
						Directories::ANSWER_SAME,
						__( 'This is the same site', 'wp-checkpoint' ),
						'claimed' === $question['kind']
							? __( 'Continues with the original storage directory and its jobs. If this is in fact a copy, it takes the directory away from the original site, and the original\'s jobs may run here.', 'wp-checkpoint' )
							: __( 'Keeps using the original storage token. If this is in fact a copy, the original site\'s jobs may run here.', 'wp-checkpoint' ),
					),
				),
			);
		}

		if ( ! empty( $state['clone_detected'] ) ) {
			$reclaim = $this->directories->reclaim();
			$verdict = $reclaim->classify();
			if ( CloneClassifier::CLONE === $verdict['verdict'] ) {
				$message = __( 'This site looks like a copy: the WordPress directory changed and the previous one still exists, or cannot be looked at from here. WP Checkpoint left the previous backup directory untouched and now uses a new one. Jobs started before (a restore in progress among them) are then the original site\'s, and are not run here.', 'wp-checkpoint' );
			} else {
				$message = __( 'The WordPress directory changed (a deployment or a move?). WP Checkpoint left the previous backup directory untouched and now uses a new one. If this is the same site, continue with the original directory: keeping the new one makes the jobs started before (a restore in progress among them) the original site\'s, and they are not run here.', 'wp-checkpoint' );
			}
			if ( $this->directories->moved_back() ) {
				$message .= ' ' . __( 'The WordPress directory went back to where an earlier move came from (as when workers of two releases take turns during a deployment). If this site is deployed in releases, set a trusted deployment root in Settings: each new release is then taken over without asking.', 'wp-checkpoint' );
			}
			$notices['clone_detected'] = array(
				'type'        => 'warning',
				'message'     => $message,
				'extra'       => '' !== $state['previous_path'] ? $state['previous_path'] : '',
				'dismissible' => true,
				'link'        => null === $question && $reclaim->marker_install_id_matches( (string) $state['previous_path'] ) ? array( ReclaimActions::confirmation_url(), __( 'This is the same site: review and continue with the original directory', 'wp-checkpoint' ) ) : array(),
				'dismiss'     => __( 'Keep the new directory', 'wp-checkpoint' ),
			);
		}

		$held = AutoUpdateHold::state();
		if ( 'restore' === $held ) {
			$notices['auto_update_restore'] = array(
				'type'        => 'info',
				'message'     => __( 'WP Checkpoint does not update itself automatically while a restore is in progress, or has failed and its work files have not been cleaned up yet (they are kept for 7 days, then removed the next time a job runs or this page is opened). Automatic updates resume after that, or when the restore completes or is cancelled; nothing needs doing.', 'wp-checkpoint' ),
				'extra'       => '',
				'dismissible' => true,
			);
		} elseif ( 'unchecked' === $held ) {
			$notices['auto_update_unchecked'] = array(
				'type'        => 'warning',
				'message'     => __( 'WP Checkpoint was not updated automatically: its job table could not be read, so a restore in progress could not be ruled out. It is updated at the next check that can read the table, or update it by hand.', 'wp-checkpoint' ),
				'extra'       => '',
				'dismissible' => true,
			);
		}

		$reason = UninstallSetting::notice_reason();
		if ( '' !== $reason ) {
			$notices['uninstall_setting'] = array(
				'type'        => 'warning',
				'message'     => UninstallSetting::NOTICE_LEFTOVER === $reason
					? __( 'On multisite, the setting to delete data on uninstall is now network-wide and starts switched off. A site-level setting was found; please confirm the network-wide setting on the Settings tab.', 'wp-checkpoint' )
					: __( 'On multisite, the setting to delete data on uninstall is now network-wide and has been initialised to off. Please confirm it on the Settings tab.', 'wp-checkpoint' ),
				'extra'       => '',
				'dismissible' => true,
				'link'        => array(
					add_query_arg(
						array(
							'page' => Page::SLUG,
							'tab'  => 'settings',
						),
						Page::base_url()
					),
					__( 'Open the Settings tab', 'wp-checkpoint' ),
				),
			);
		}

		if ( ! empty( $state['auto_reclaimed'] ) && is_array( $state['auto_reclaimed'] ) ) {
			$notices['auto_reclaimed'] = array(
				'type'        => 'info',
				'message'     => __( 'A new release was deployed and WP Checkpoint continued with the original storage directory automatically (trusted deployment root).', 'wp-checkpoint' ),
				'extra'       => (string) $state['auto_reclaimed']['from'] . ' → ' . (string) $state['auto_reclaimed']['to'],
				'dismissible' => true,
			);
		}

		$verification = is_array( $state['verification'] ) ? $state['verification'] : array();
		$status       = isset( $verification['status'] ) ? $verification['status'] : '';
		$under_web    = in_array( $state['source'], array( Directories::SOURCE_CONTENT, Directories::SOURCE_CUSTOM ), true ) && '' !== Protection::url_for( (string) $state['path'] );

		if ( $under_web && Protection::STATUS_EXPOSED === $status ) {
			$notices['exposed'] = array(
				'type'        => 'error',
				'message'     => __( 'Backups in the storage directory can be downloaded by anyone. Your web server ignores the .htaccess file; add the rule below to your server configuration and reload it.', 'wp-checkpoint' ),
				'extra'       => $this->server_hint( (string) $state['path'] ),
				'dismissible' => true,
			);
		} elseif ( $under_web && Protection::STATUS_UNVERIFIED === $status ) {
			$notices['unverified'] = array(
				'type'        => 'warning',
				'message'     => __( 'WP Checkpoint could not confirm that the storage directory is protected from direct download. If your server is not Apache or LiteSpeed, add the rule below.', 'wp-checkpoint' ),
				'extra'       => $this->server_hint( (string) $state['path'] ),
				'dismissible' => true,
			);
		} elseif ( Protection::unchecked( $state ) ) {
			// Not checked yet: the check is a request, made only when an administrator asks for it.
			$notices['unchecked'] = array(
				'type'        => 'warning',
				'message'     => __( 'WP Checkpoint has not checked yet whether the storage directory is protected from direct download: the check is a request to your own site, made when you ask for it. Use "Re-verify directory protection" on the Tools tab. If your server is not Apache or LiteSpeed, it needs the rule below.', 'wp-checkpoint' ),
				'extra'       => $this->server_hint( (string) $state['path'] ),
				'dismissible' => true,
				'link'        => array(
					add_query_arg(
						array(
							'page' => Page::SLUG,
							'tab'  => 'tools',
						),
						Page::base_url()
					),
					__( 'Open the Tools tab', 'wp-checkpoint' ),
				),
			);
		}

		// The newest backup is incomplete (something it should hold is not in it): an event, closed for that backup.
		$backups    = $this->directories->backups();
		$incomplete = '' === $backups ? null : ( new BackupStore( $backups ) )->newest_incomplete();
		if ( null !== $incomplete ) {
			$notices['incomplete_backup'] = array(
				'type'        => 'warning',
				'message'     => sprintf(
					/* translators: 1: backup name, 2: what is not in it, e.g. "3 files or directories could not be read; the plugins group was refused: …" */
					__( 'The newest backup, %1$s, is incomplete: %2$s.', 'wp-checkpoint' ),
					$incomplete['base'],
					implode( '; ', CompletenessText::reasons( $incomplete['of'] ) )
				),
				'extra'       => '',
				'dismissible' => true,
				'seen'        => $incomplete['base'],
				'link'        => array(
					add_query_arg(
						array(
							'page'   => Page::SLUG,
							'tab'    => 'backups',
							'backup' => $incomplete['base'],
						),
						Page::base_url()
					),
					__( 'See what is not in it', 'wp-checkpoint' ),
				),
			);
		}

		return $notices + $this->everywhere();
	}

	/**
	 * The notices shown on every admin page, keyed by id: that the latest restore this installation manages ended
	 * with the site put back (PutBackNotice), and that WordPress's scheduled events do not run while the cron rule
	 * takes the site as held (Restore\HeldCron::notice(): the two files in the WordPress directory, no query).
	 * One statement on the jobs table at most, and the storage directories
	 * are not resolved for it (that looks at the file system, and may choose a new directory when the site moved:
	 * not what opening the dashboard does): which jobs are this installation's is told by the tokens of the stored
	 * state, taken only when that state is of this WordPress directory (Directories::settled_tokens(): none for a
	 * site copied or moved until a request that resolves the directories has seen to it, none while a detected copy
	 * is not resolved, and then no notice).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function everywhere(): array {
		$job    = JobRepository::latest_restore( Directories::settled_tokens() );
		$notice = null === $job ? array() : PutBackNotice::notice( $job );
		$out    = array() === $notice ? array() : array( PutBackNotice::ID => $notice );
		$cron   = HeldCron::notice();
		return array() === $cron ? $out : $out + array( HeldCron::NOTICE => $cron );
	}

	/**
	 * Print the notices: all of them on the plugin page, on any other admin page those of everywhere(). A user
	 * who may not manage the plugin is shown none, and nothing is read for one.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! Guard::current_user_can() ) {
			return;
		}
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_page   = $screen && Page::is_screen( (string) $screen->id );
		$notices   = $on_page ? $this->notices() : $this->everywhere();
		$dismissed = array() === $notices ? array() : $this->dismissed();
		$token     = $on_page ? (string) $this->directories->state()['token'] : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation state.
		$on_tools = isset( $_GET['tab'] ) && 'tools' === sanitize_key( wp_unslash( $_GET['tab'] ) );

		foreach ( $notices as $id => $notice ) {
			if ( $notice['dismissible'] && isset( $dismissed[ $id ] ) && ( isset( $notice['seen'] ) ? $notice['seen'] : $token ) === $dismissed[ $id ] ) {
				continue;
			}
			// The Tools tab shows the same facts as rows with actions; avoid two copies of the server rule.
			if ( $on_tools && in_array( $id, array( 'exposed', 'unverified', 'unchecked', 'clone_detected' ), true ) ) {
				continue;
			}
			?>
			<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> wpcheckpoint-notice">
				<p><?php echo esc_html( $notice['message'] ); ?></p>
				<?php if ( '' !== $notice['extra'] ) : ?>
					<pre class="wpcheckpoint-notice-extra"><?php echo esc_html( $notice['extra'] ); ?></pre>
				<?php endif; ?>
				<?php if ( ! empty( $notice['link'] ) ) : ?>
					<p><a class="button button-primary button-small" href="<?php echo esc_url( $notice['link'][0] ); ?>"><?php echo esc_html( $notice['link'][1] ); ?></a>
				<?php elseif ( $notice['dismissible'] ) : ?>
					<p>
				<?php endif; ?>
				<?php if ( $notice['dismissible'] ) : ?>
					<a class="button button-small" href="<?php echo esc_url( $this->dismiss_url( $id ) ); ?>"><?php echo esc_html( isset( $notice['dismiss'] ) ? $notice['dismiss'] : __( 'Dismiss', 'wp-checkpoint' ) ); ?></a></p>
				<?php endif; ?>
				<?php foreach ( isset( $notice['answers'] ) ? $notice['answers'] : array() as $answer ) : ?>
					<form method="post" action="<?php echo esc_url( Page::post_url() ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( SiteIdentityActions::ACTION ); ?>" />
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( Guard::nonce( SiteIdentityActions::NONCE ) ); ?>" />
						<input type="hidden" name="<?php echo esc_attr( SiteIdentityActions::FIELD ); ?>" value="<?php echo esc_attr( $answer[0] ); ?>" />
						<input type="hidden" name="<?php echo esc_attr( SiteIdentityActions::QUESTION ); ?>" value="<?php echo esc_attr( $notice['question'] ); ?>" />
						<p><button type="submit" class="button"><?php echo esc_html( $answer[1] ); ?></button> <?php echo esc_html( $answer[2] ); ?></p>
					</form>
				<?php endforeach; ?>
			</div>
			<?php
		}
	}

	/**
	 * The admin-post handler that records a dismissal.
	 *
	 * @return void
	 */
	public function dismiss(): void {
		Guard::require_admin_post( self::NONCE_ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by require_admin_post() above.
		$id = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		$this->record_dismissal( $id );

		wp_safe_redirect( add_query_arg( 'page', Page::SLUG, Page::base_url() ) );
		exit;
	}

	/**
	 * Store the dismissal for the current user; a clone notice is acknowledged in the state instead. A notice
	 * that names what it was seen for ("seen": the put-back notice's job and the time its failure ended) is dismissed for
	 * that, under its one id;
	 * the others for the storage token.
	 *
	 * @param string $id Notice id.
	 * @return void
	 */
	public function record_dismissal( string $id ): void {
		$notices = $this->notices();
		if ( ! array_key_exists( $id, $notices ) ) {
			return;
		}
		if ( 'clone_detected' === $id ) {
			$this->directories->acknowledge_clone();
			// Jobs bound to the previous directory can never continue now.
			( new JobRepository( $this->directories ) )->settle_storage();
			return;
		}
		if ( 'auto_reclaimed' === $id ) {
			$this->directories->clear_auto_reclaimed();
			return;
		}
		$dismissed        = $this->dismissed();
		$dismissed[ $id ] = isset( $notices[ $id ]['seen'] ) ? (string) $notices[ $id ]['seen'] : (string) $this->directories->state()['token'];
		update_user_meta( get_current_user_id(), self::USER_META, $dismissed );
	}

	/**
	 * Dismissals stored for the current user.
	 *
	 * @return array<string, string>
	 */
	private function dismissed(): array {
		$meta = get_user_meta( get_current_user_id(), self::USER_META, true );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * URL of the dismiss action.
	 *
	 * @param string $id Notice id.
	 * @return string
	 */
	private function dismiss_url( string $id ): string {
		return add_query_arg(
			array(
				'action'   => self::DISMISS_ACTION,
				'notice'   => $id,
				'_wpnonce' => Guard::nonce( self::NONCE_ACTION ),
			),
			Page::post_url()
		);
	}

	/**
	 * Configuration hint for the detected server.
	 *
	 * @param string $path Storage base directory.
	 * @return string
	 */
	private function server_hint( string $path ): string {
		$server = Protection::server();
		if ( 'apache' === $server || 'litespeed' === $server ) {
			return __( 'Apache/LiteSpeed: make sure the virtual host allows .htaccess files (AllowOverride Limit or All) for wp-content.', 'wp-checkpoint' );
		}
		return "# nginx\n" . Protection::nginx_snippet( basename( $path ) );
	}
}
