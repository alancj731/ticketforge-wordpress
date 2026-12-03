<?php
/**
 * Plugin bootstrap.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge;

use Ticketforge\Admin\AdminAssets;
use Ticketforge\Admin\AdminNotices;
use Ticketforge\Admin\DashboardWidget;
use Ticketforge\Admin\ProjectFields;
use Ticketforge\Admin\SettingsPage;
use Ticketforge\Admin\TicketFieldsMetaBox;
use Ticketforge\Admin\TicketListTable;
use Ticketforge\Cli\CliModule;
use Ticketforge\Contracts\Hookable;
use Ticketforge\Database\Migrations\M001CreateTicketTables;
use Ticketforge\Database\Migrations\M002CreateWatchersTable;
use Ticketforge\Database\Migrator;
use Ticketforge\Database\Tables;
use Ticketforge\Database\Transaction;
use Ticketforge\Domain\Workflow;
use Ticketforge\Blocks\Blocks;
use Ticketforge\Cache\CacheInvalidation;
use Ticketforge\Frontend\AccessGate;
use Ticketforge\Jobs\ActionSchedulerQueue;
use Ticketforge\Jobs\DeliverWebhook;
use Ticketforge\Jobs\EventRelay;
use Ticketforge\Jobs\JobsModule;
use Ticketforge\Jobs\Mailer;
use Ticketforge\Jobs\PruneActivity;
use Ticketforge\Jobs\Queue;
use Ticketforge\Jobs\SendDigest;
use Ticketforge\Jobs\SendNotifications;
use Ticketforge\Frontend\FormHandler;
use Ticketforge\Frontend\Router;
use Ticketforge\PostType\LabelTaxonomy;
use Ticketforge\PostType\ProjectTaxonomy;
use Ticketforge\PostType\TicketLifecycle;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Repository\ActivityRepository;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\SequenceRepository;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Repository\WatcherRepository;
use Ticketforge\Security\Capabilities;
use Ticketforge\Security\RateLimiter;
use Ticketforge\Security\Roles;
use Ticketforge\Rest\RestModule;
use Ticketforge\Rest\TicketSerializer;
use Ticketforge\Service\CommentService;
use Ticketforge\Service\TicketService;
use Ticketforge\Service\UserDirectory;
use Ticketforge\Service\WatchService;

/**
 * The composition root: the one place that creates every service and wires it to WordPress.
 *
 * Other classes receive their dependencies through their constructors (dependency injection),
 * which makes them easy to test and keeps "new" calls out of business logic.
 */
final class Plugin {

	/**
	 * The single shared instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Lazily created services, keyed by class name.
	 *
	 * @var array<string, object>
	 */
	private array $services = [];

	/**
	 * Get the shared plugin instance.
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Register every module's hooks. Runs on `plugins_loaded`.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'init', [ $this, 'load_textdomain' ] );

		foreach ( $this->modules() as $module ) {
			$module->register_hooks();
		}

		/**
		 * Fires after Ticketforge has registered all of its hooks.
		 *
		 * @param Plugin $plugin The plugin instance, so extensions can reach its services.
		 */
		do_action( 'ticketforge/booted', $this );
	}

	/**
	 * Make strings translatable (languages/ticketforge-xx_XX.mo).
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'ticketforge', false, dirname( plugin_basename( PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * The modules that make up the plugin. Each one registers its own hooks.
	 *
	 * @return list<Hookable>
	 */
	private function modules(): array {
		$modules = [
			$this->migrator(),
			new TicketPostType(),
			new ProjectTaxonomy(),
			new LabelTaxonomy(),
			new TicketLifecycle( $this->ticket_repository(), $this->activity_repository() ),
			new Roles(),
			new Capabilities( $this->ticket_repository() ),
			$this->comments(),
			$this->watching(),
			new EventRelay( $this->queue() ),
			new JobsModule( $this ),
			new CacheInvalidation(),
			$this->router(),
			new AccessGate(),
			new Blocks(),
			new FormHandler( $this->tickets(), $this->comments(), $this->projects(), $this->rate_limiter(), $this->watching() ),
			new RestModule( $this ),
			new CliModule( $this ),
		];

		// wp-admin only: don't even create these objects on front-end requests.
		if ( is_admin() ) {
			$notices = new AdminNotices();
			array_push(
				$modules,
				$notices,
				new TicketFieldsMetaBox( $this->tickets(), $this->ticket_repository(), $this->projects(), $this->users(), $notices ),
				new TicketListTable( $this->ticket_repository(), $this->tables(), $this->users() ),
				new ProjectFields( $this->users() ),
				new SettingsPage(),
				new DashboardWidget( $this->ticket_repository() ),
				new AdminAssets(),
			);
		}

		return $modules;
	}

	/*
	 * -------------------------------------------------------------------------
	 * Services. Each is created on first use and then reused.
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Custom table names.
	 */
	public function tables(): Tables {
		return $this->service( Tables::class, fn (): Tables => new Tables( $this->wpdb()->prefix ) );
	}

	/**
	 * Schema migrator.
	 */
	public function migrator(): Migrator {
		return $this->service(
			Migrator::class,
			fn (): Migrator => new Migrator(
				$this->wpdb(),
				$this->tables(),
				[
					new M001CreateTicketTables(),
					new M002CreateWatchersTable(),
				]
			)
		);
	}

	/**
	 * The ticket workflow (allowed status transitions).
	 *
	 * Developers can customise it with the `ticketforge/workflow/transitions` filter.
	 */
	public function workflow(): Workflow {
		return $this->service(
			Workflow::class,
			static function (): Workflow {
				/**
				 * Filters the allowed status transitions.
				 *
				 * @param array<string, list<string>> $transitions Map of status => statuses it may move to.
				 */
				$transitions = apply_filters( 'ticketforge/workflow/transitions', Workflow::DEFAULT_TRANSITIONS );

				// Cast defensively: a buggy filter must not take the whole site down.
				return Workflow::from_array( (array) $transitions );
			}
		);
	}

	/**
	 * Ticket storage.
	 */
	public function ticket_repository(): TicketRepository {
		return $this->service( TicketRepository::class, fn (): TicketRepository => new TicketRepository( $this->wpdb(), $this->tables() ) );
	}

	/**
	 * Project storage.
	 */
	public function projects(): ProjectRepository {
		return $this->service( ProjectRepository::class, static fn (): ProjectRepository => new ProjectRepository() );
	}

	/**
	 * Activity log storage.
	 */
	public function activity_repository(): ActivityRepository {
		return $this->service( ActivityRepository::class, fn (): ActivityRepository => new ActivityRepository( $this->wpdb(), $this->tables() ) );
	}

	/**
	 * The ticket application service: create, update, transition, delete.
	 */
	public function tickets(): TicketService {
		return $this->service(
			TicketService::class,
			fn (): TicketService => new TicketService(
				$this->ticket_repository(),
				$this->projects(),
				new SequenceRepository( $this->wpdb(), $this->tables() ),
				$this->activity_repository(),
				$this->workflow(),
				new Transaction( $this->wpdb() ),
			)
		);
	}

	/**
	 * User lookups (assignable users, display names).
	 */
	public function users(): UserDirectory {
		return $this->service( UserDirectory::class, static fn (): UserDirectory => new UserDirectory() );
	}

	/**
	 * Rate limiter for user actions (ticket creation, comments).
	 */
	public function rate_limiter(): RateLimiter {
		return $this->service( RateLimiter::class, static fn (): RateLimiter => new RateLimiter() );
	}

	/**
	 * Pretty ticket URLs (/tickets/WEB-42/).
	 */
	public function router(): Router {
		return $this->service( Router::class, fn (): Router => new Router( $this->ticket_repository(), $this->projects() ) );
	}

	/**
	 * Ticket comments.
	 */
	public function comments(): CommentService {
		return $this->service( CommentService::class, fn (): CommentService => new CommentService( $this->activity_repository() ) );
	}

	/**
	 * Turns tickets, activity and comments into API/JSON arrays.
	 */
	public function serializer(): TicketSerializer {
		return $this->service(
			TicketSerializer::class,
			fn (): TicketSerializer => new TicketSerializer( $this->users(), $this->projects(), $this->ticket_repository(), $this->workflow(), $this->watching() )
		);
	}

	/**
	 * Watchers: who follows which ticket.
	 */
	public function watching(): WatchService {
		return $this->service( WatchService::class, fn (): WatchService => new WatchService( new WatcherRepository( $this->wpdb(), $this->tables() ) ) );
	}

	/**
	 * Background job queue.
	 */
	public function queue(): Queue {
		return $this->service( Queue::class, static fn (): Queue => new ActionSchedulerQueue() );
	}

	/**
	 * HTML email sender.
	 */
	public function mailer(): Mailer {
		return $this->service( Mailer::class, static fn (): Mailer => new Mailer() );
	}

	/**
	 * Job: notification emails.
	 */
	public function notification_job(): SendNotifications {
		return $this->service( SendNotifications::class, fn (): SendNotifications => new SendNotifications( $this->ticket_repository(), $this->watching(), $this->users(), $this->mailer() ) );
	}

	/**
	 * Job: webhook delivery.
	 */
	public function webhook_job(): DeliverWebhook {
		return $this->service( DeliverWebhook::class, fn (): DeliverWebhook => new DeliverWebhook( $this->ticket_repository(), $this->serializer(), $this->queue() ) );
	}

	/**
	 * Job: daily digest.
	 */
	public function digest_job(): SendDigest {
		return $this->service( SendDigest::class, fn (): SendDigest => new SendDigest( $this->ticket_repository(), $this->mailer() ) );
	}

	/**
	 * Job: activity pruning.
	 */
	public function prune_job(): PruneActivity {
		return $this->service( PruneActivity::class, fn (): PruneActivity => new PruneActivity( $this->activity_repository() ) );
	}

	/**
	 * WordPress's database connection.
	 */
	public function wpdb(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	/**
	 * Create a service once and reuse it afterwards (a tiny service container).
	 *
	 * @template T of object
	 * @param string   $id      Service identifier (a class name).
	 * @param callable $factory Creates the service the first time it is needed.
	 * @return object
	 *
	 * @phpstan-param class-string<T> $id
	 * @phpstan-param callable(): T $factory
	 * @phpstan-return T
	 */
	private function service( string $id, callable $factory ): object {
		if ( ! isset( $this->services[ $id ] ) ) {
			$this->services[ $id ] = $factory();
		}

		/**
		 * The factory guarantees the type.
		 *
		 * @var T
		 */
		return $this->services[ $id ];
	}

	/**
	 * Cache-busting version for a plugin asset: the file's modification time, so browsers
	 * fetch a new copy whenever the file changes (in development and after every deploy).
	 *
	 * @param string $relative_path Path inside the plugin, e.g. "assets/ui.css".
	 */
	public static function asset_version( string $relative_path ): string {
		$mtime = filemtime( plugin_dir_path( PLUGIN_FILE ) . $relative_path );
		return false === $mtime ? VERSION : (string) $mtime;
	}

	/**
	 * Runs once when an administrator activates the plugin.
	 *
	 * Activation happens before `init`, so we register our content types by hand
	 * before flushing rewrite rules, otherwise /tickets/ URLs would 404.
	 */
	public static function activate(): void {
		$plugin = self::instance();
		$plugin->migrator()->migrate();
		( new Roles() )->sync();

		( new TicketPostType() )->register();
		( new ProjectTaxonomy() )->register();
		( new LabelTaxonomy() )->register();
		flush_rewrite_rules();
	}

	/**
	 * Runs when the plugin is deactivated. Never delete data here: that's uninstall.php's job.
	 */
	public static function deactivate(): void {
		flush_rewrite_rules();
	}
}
