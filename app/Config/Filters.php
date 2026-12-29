<?php

namespace Config;

use App\Filters\ApiCors;
use App\Filters\Csrf;
use App\Filters\DemoGuard;
use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\Cors;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;
use Modules\Admin\Filters\WelcomeRedirect;
use Modules\Identity\Filters\ApplyLocale;
use Modules\Identity\Filters\DeviceToken;
use Modules\Identity\Filters\RequireAccount;
use Modules\Identity\Filters\RequireAdmin;
use Modules\Identity\Filters\RequireProfile;

class Filters extends BaseFilters
{
    /**
     * Configures aliases for Filter classes to
     * make reading things nicer and simpler.
     *
     * @var array<string, class-string|list<class-string>>
     *
     * [filter_name => classname]
     * or [filter_name => [classname1, classname2, ...]]
     */
    public array $aliases = [
        'account'       => RequireAccount::class,
        'apicors'       => ApiCors::class,
        'admin'         => RequireAdmin::class,
        'device'        => DeviceToken::class,
        'locale'        => ApplyLocale::class,
        'profile'       => RequireProfile::class,
        'csrf'          => Csrf::class,
        'demo'          => DemoGuard::class,
        'welcome'       => WelcomeRedirect::class,
        'toolbar'       => DebugToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'cors'          => Cors::class,
        'forcehttps'    => ForceHTTPS::class,
        'pagecache'     => PageCache::class,
        'performance'   => PerformanceMetrics::class,
    ];

    /**
     * List of special required filters.
     *
     * The filters listed here are special. They are applied before and after
     * other kinds of filters, and always applied even if a route does not exist.
     *
     * Filters set by default provide framework functionality. If removed,
     * those functions will no longer work.
     *
     * @see https://codeigniter.com/user_guide/incoming/filters.html#provided-filters
     *
     * @var array{before: list<string>, after: list<string>}
     */
    public array $required = [
        'before' => [
            'forcehttps', // Force Global Secure Requests
            'pagecache',  // Web Page Caching
        ],
        'after' => [
            'pagecache',   // Web Page Caching
            'performance', // Performance Metrics
            'apicors',     // Also on refusals of the filters before the route
        ],
    ];

    /**
     * List of filter aliases that are always
     * applied before and after every request.
     *
     * @var array{
     *     before: array<string, array{except: list<string>|string}>|list<string>,
     *     after: array<string, array{except: list<string>|string}>|list<string>
     * }
     */
    public array $globals = [
        'before' => [
            // 'honeypot',
            // First: a request with a device token is judged by the token alone, and
            // keeps its profile and language on the device instead of in a session.
            'device' => ['except' => ['ping', 'stream/*']],
            // Then, so that every later message is in the visitor's language.
            'locale' => ['except' => ['ping', 'stream/*', 'artwork/*']],
            // The public demo (PMS_DEMO=1) refuses changes. No exceptions: it is deny by default.
            'demo',
            // Deny by default: every route needs a signed-in account unless listed here
            // or in DeviceRoutes (a method and path, as for POST api/v1/devices;
            // GET api/v1/server and the CORS preflight are there too).
            // Static files are served by Nginx and never reach PHP.
            // stream/* and artwork/* carry their own credential in the path.
            'account' => ['except' => ['ping', 'stream/*', 'artwork/*', 'login', 'login/*', 'invite/*', 'recover/*', 'setup', 'api/v1/auth/login']],
            // Streaming and picture requests carry a token instead of cookies.
            'csrf' => ['except' => ['ping', 'stream/*', 'artwork/*']],
            // 'invalidchars',
        ],
        'after' => [
            // The toolbar stores request data: never let it see playback tokens, signed addresses, passwords or PINs.
            'toolbar' => ['except' => ['ping', 'stream/*', 'artwork/*', 'login', 'login/*', 'invite/*', 'recover/*', 'app-signin', 'setup', 'account', 'account/*', 'pair', 'libraries', 'libraries/*', 'admin/*', 'api/v1/*', 'images/*']],
            // 'honeypot',
            // 'secureheaders',
        ],
    ];

    /**
     * List of filter aliases that works on a
     * particular HTTP method (GET, POST, etc.).
     *
     * Example:
     * 'POST' => ['foo', 'bar']
     *
     * If you use this, you should disable auto-routing because auto-routing
     * permits any HTTP method to access a controller. Accessing the controller
     * with a method you don't expect could bypass the filter.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * List of filter aliases that should run on any
     * before or after URI patterns.
     *
     * Example:
     * 'isLoggedIn' => ['before' => ['account/*', 'profiles/*']]
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [
        // The start page only: a new administrator is led through the setup (/welcome).
        'welcome' => ['before' => ['/']],
    ];
}
