<?php

use App\Jobs\ProcessWebhookJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Jobs\UpdateMessageStatusJob;
use Illuminate\Support\Str;

/*
 * Spec section 11: one supervisor per queue so a slow queue never blocks another.
 * Worker counts limit concurrency only; the send rate is enforced separately by the
 * account rate limiter (messages/second) and the rolling 24-hour recipient counter.
 */
$pools = [
    'campaign-control' => [
        'connection' => 'redis', 'queue' => ['campaign-control'], 'balance' => false,
        'maxProcesses' => 1, 'minProcesses' => 1, 'memory' => 256, 'tries' => 3, 'timeout' => 600, 'nice' => 0,
    ],
    'whatsapp-send' => [
        'connection' => 'redis', 'queue' => ['whatsapp-send', 'message-retry'], 'balance' => 'auto',
        'autoScalingStrategy' => 'size', 'minProcesses' => 1, 'maxProcesses' => (int) env('HORIZON_SEND_WORKERS', 5), 'balanceMaxShift' => 1, 'balanceCooldown' => 3,
        'memory' => 128, 'tries' => 1, 'timeout' => 30, 'nice' => 0,
    ],
    'imports' => [
        'connection' => 'redis', 'queue' => ['imports'], 'balance' => 'simple',
        'minProcesses' => 1, 'maxProcesses' => 2, 'memory' => 512, 'tries' => 3, 'timeout' => 900, 'nice' => 5,
    ],
    'analytics' => [
        'connection' => 'redis', 'queue' => ['analytics', 'default'], 'balance' => false,
        'maxProcesses' => 1, 'minProcesses' => 1, 'memory' => 256, 'tries' => 3, 'timeout' => 300, 'nice' => 10,
    ],
    'webhooks' => [
        'connection' => 'redis', 'queue' => ['webhooks'], 'balance' => false,
        'maxProcesses' => (int) env('HORIZON_WEBHOOK_WORKERS', 2), 'minProcesses' => (int) env('HORIZON_WEBHOOK_WORKERS', 2), 'memory' => 128, 'tries' => 5, 'timeout' => 60, 'nice' => 0,
    ],
];

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web', 'auth'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 5,
        'pending' => 60,
        'completed' => 5,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // High-volume jobs: not kept in the "completed jobs" list (they still count in metrics, and
        // failures are still kept). At 80 sends/s plus up to 3 webhooks per message, keeping them would
        // fill Redis within an hour.
        SendWhatsAppMessageJob::class,
        ProcessWebhookJob::class,
        UpdateMessageStatusJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    // Horizon merges 'defaults' into every environment, so pools are listed per environment below.
    'defaults' => [],

    // Each Docker worker container starts Horizon with --environment=<name> and runs only its pools.
    'environments' => [
        'campaign' => array_intersect_key($pools, array_flip(['campaign-control', 'whatsapp-send', 'imports', 'analytics'])),
        'webhooks' => array_intersect_key($pools, array_flip(['webhooks'])),
        // Local development: everything in one process.
        'local' => array_replace_recursive($pools, [
            'whatsapp-send' => ['maxProcesses' => 2],
            'imports' => ['maxProcesses' => 1],
            'webhooks' => ['maxProcesses' => 1, 'minProcesses' => 1],
        ]),
        // Tests: queues run synchronously, no supervisors needed.
        'testing' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
