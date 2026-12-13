<?php

define('VERSION', '3.0.1');
define('RUNDEPLOY', false);

ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
session_start();

if (empty($_SESSION['CSRF_TOKEN'])) {
    $_SESSION['CSRF_TOKEN'] = bin2hex(random_bytes(32));
}

function get_directories()
{
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (preg_match('/\A(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])(?::[0-9]{1,5})?\z/', $host) !== 1) {
        http_response_code(400);
        exit('Invalid request host.');
    }
    $requestUri = $_SERVER['REQUEST_URI'];
    $installUrl = parse_url($requestUri, PHP_URL_PATH) ?: '/';
    $fullInstallUrl = $protocol . $host . $installUrl;
    $docroot = realpath($_SERVER['DOCUMENT_ROOT']) ?? '';
    $current_dir = realpath(dirname(__FILE__)) ?: dirname(__FILE__);
    $serverSoftware = strtolower((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''));
    $webserver = 'Unknown';
    if (str_contains($serverSoftware, 'nginx')) {
        $webserver = 'Nginx';
    } elseif (str_contains($serverSoftware, 'apache')) {
        $webserver = 'Apache';
    } elseif (str_contains($serverSoftware, 'litespeed')) {
        $webserver = 'LiteSpeed';
    }
    $docroot_has_public_dir = basename($docroot) === 'public';
    $is_in_docroot = $current_dir === $docroot;
    $is_in_public = basename($current_dir) === 'public';
    $base_dir = $current_dir;
    if ($is_in_public) {
        $candidateBaseDir = realpath($current_dir . '/..');
        if ($candidateBaseDir !== false && is_writable($candidateBaseDir)) {
            $base_dir = $candidateBaseDir;
        } else {
            $is_in_public = false;
        }
    }

    if (str_ends_with($installUrl, basename(__FILE__))) {
        $webrootUrl = substr($installUrl, 0, -strlen(basename(__FILE__)));
        if (!str_starts_with($webrootUrl, '/')) {
            $webrootUrl = '/' . $webrootUrl;
        }
        if (
            $is_in_public && is_file($base_dir . '/artisan') && !is_link($base_dir . '/artisan')
            && preg_match('~/public/?$~', $webrootUrl) === 1
        ) {
            $webrootUrl = preg_replace('~/public/?$~', '/', $webrootUrl);
        }
    } else {
        $webrootUrl = '/';
    }
    $fullWebrootUrl = $protocol . $host . $webrootUrl;

    $projectRootInsideDocroot = $docroot !== ''
        && str_starts_with($base_dir, $docroot . DIRECTORY_SEPARATOR);
    $routing_helper_needed = !$is_in_public
        || $is_in_public && $projectRootInsideDocroot && $base_dir !== $docroot;
    $htaccess_needed = $routing_helper_needed && $webserver !== 'Nginx';
    $nginx_config_needed = $routing_helper_needed && $webserver === 'Nginx';

    return [
        'docroot' => $docroot,
        'current_dir' => $current_dir,
        'base_dir' => $base_dir,
        'webroot' => $webrootUrl,
        'full_webroot' => $fullWebrootUrl,
        'url' => $installUrl,
        'full_url' => $fullInstallUrl,
        'docroot_has_public_dir' => $docroot_has_public_dir,
        'is_in_docroot' => $is_in_docroot,
        'is_in_public' => $is_in_public,
        'laravel_public_dir' => basename($current_dir) === 'public'
            ? $current_dir
            : $current_dir . DIRECTORY_SEPARATOR . 'public',
        'webserver' => $webserver,
        'routing_helper_needed' => $routing_helper_needed,
        'htaccess_needed' => $htaccess_needed,
        'nginx_config_needed' => $nginx_config_needed,
        'full_deploy_url' => $protocol . $host . rtrim(dirname($installUrl), '/') . '/deploy.php',
        'webroot_modification_needed' => $webrootUrl == '/' ? false : true,

    ];
}

$is_windows = str_starts_with(PHP_OS_FAMILY, 'Windows');
$dirs = get_directories();
$base_dir = $dirs['base_dir'];
$public_dir = $dirs['current_dir'];
function status_check()
{
    $dirs = get_directories();
    $docroot = $dirs['docroot'];
    $current_dir = $dirs['current_dir'];
    $current_dir_check = is_writable($current_dir);
    $is_in_docroot = $current_dir == $docroot;
    $base_dir = $dirs['base_dir'];
    $base_dir_check = is_writable($base_dir);
    $webrootUrl = $dirs['webroot'];
    $php_exe = get_php_executable();
    $php_version = get_command_version([$php_exe, '--version']);
    $composer_version = get_command_version(get_composer_command($php_exe, ['--version']));
    $git_version = get_command_version(['git', '--version']);
    $npm_version = get_command_version(['npm', '--version']);
    $ssh_version = get_command_version(['ssh', '-V']);
    $requiredExtensions = ['ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pdo', 'session', 'tokenizer', 'xml'];
    $missingExtensions = array_values(array_filter($requiredExtensions, static fn(string $extension): bool => !extension_loaded($extension)));
    $status_check = [
        'webserver' => [
            'check' => 'Web server',
            'require' => 'Apache / Nginx',
            'current' => $dirs['webserver'],
            'status' => true,
            'optional' => true,
            'value' => $dirs['webserver'],
        ],
        'os' => [
            'check' => 'Operation System',
            'require' => 'Linux / Windows / Darwin',
            'current' => PHP_OS_FAMILY,
            'status' => in_array(PHP_OS_FAMILY, ['Linux', 'Windows', 'Darwin']),
            'optional' => false,
            'value' => PHP_OS_FAMILY,
        ],
        'php' => [
            'check' => 'PHP Version',
            'require' => '8.x.x or higher',
            'current' => PHP_VERSION,
            'status' => PHP_MAJOR_VERSION >= 8,
            'optional' => false,
            'value' => PHP_VERSION
        ],
        'php_extensions' => [
            'check' => 'Laravel PHP extensions',
            'require' => implode(', ', $requiredExtensions),
            'current' => $missingExtensions === [] ? 'All available' : 'Missing: ' . implode(', ', $missingExtensions),
            'status' => $missingExtensions === [],
            'optional' => false,
            'value' => $missingExtensions,
        ],
        'proc_open' => [
            'check' => 'Shell-free process execution',
            'require' => 'proc_open enabled',
            'current' => function_exists('proc_open') ? 'Available' : 'Disabled',
            'status' => function_exists('proc_open'),
            'optional' => false,
            'value' => function_exists('proc_open'),
        ],
        'is_in_docroot' => [
            'check' => 'Document root' . PHP_EOL . $docroot,
            'require' => 'script located in document root',
            'current' => $is_in_docroot ? 'Yes' : 'No',
            'status' => $is_in_docroot ? true : 'MODIFICATION NEEDED',
            'optional' => true,
            'value' => $is_in_docroot,
        ],
        'base_directory' => [
            'check' => 'Base directory' . PHP_EOL . ($base_dir ?: 'N/A'),
            'require' => 'writable',
            'current' => $base_dir_check ? 'Yes' : 'No',
            'status' => $base_dir_check ? true : 'MODIFICATION NEEDED',
            'optional' => true,
            'value' => $base_dir,
        ],
        'public_directory' => [
            'check' => 'Public directory' . PHP_EOL . $current_dir,
            'require' => 'writable',
            'current' => $current_dir_check ? 'Yes' : 'No',
            'status' => $current_dir_check,
            'optional' => false,
            'value' => $current_dir,
        ],
        'webroot' => [
            'check' => 'Webroot',
            'require' => '/',
            'current' => $webrootUrl,
            'status' => $dirs['webroot_modification_needed'] ? 'MODIFICATION NEEDED' : true,
            'optional' => true,
            'value' => $webrootUrl,
        ],
        'htaccess_needed' => [
            'check' => 'Laravel public routing',
            'require' => $dirs['nginx_config_needed']
                ? 'Nginx server configuration'
                : ($dirs['htaccess_needed'] ? 'Apache .htaccess' : 'not needed'),
            'current' => $dirs['nginx_config_needed']
                ? 'Nginx detected; configure manually (no .htaccess will be created)'
                : ($dirs['htaccess_needed'] ? 'Apache .htaccess will be generated' : 'not needed'),
            'status' => $dirs['routing_helper_needed'] ? 'MODIFICATION NEEDED' : true,
            'optional' => true,
            'value' => $dirs['routing_helper_needed'],
        ],
        'phpexe' => [
            'check' => 'PHP Executable' . PHP_EOL . trim($php_exe, "'\""),
            'require' => PHP_VERSION,
            'current' => $php_version ?: 'Not found',
            'status' => version_compare($php_version, PHP_VERSION, '='),
            'optional' => false,
            'value' => trim($php_exe, "'\""),
        ],
        'composer' => [
            'check' => 'Composer',
            'require' => '2.x.x or higher',
            'current' => $composer_version ?: 'Not found',
            'status' => version_compare($composer_version, '2', '>='),
            'optional' => false,
            'value' => $composer_version,
        ],
        'git' => [
            'check' => 'GIT',
            'require' => '2.x.x or higher',
            'current' => $git_version ?: 'Not found',
            'status' => version_compare($git_version, '2', '>='),
            'optional' => false,
            'value' => $git_version,
        ],
        'npm' => [
            'check' => 'npm (Node.js)',
            'require' => 'only when package.json defines a build script',
            'current' => $npm_version ?: 'Not found',
            'status' => version_compare($npm_version, '10', '>='),
            'optional' => true,
            'value' => $npm_version,
        ],
        'ssh' => [
            'check' => 'SSH',
            'require' => '(optional)',
            'current' => $ssh_version ?: 'Not found',
            'status' => $ssh_version !== false,
            'optional' => true,
            'value' => $ssh_version,
        ],
    ];
    return $status_check;
}

$error = null;

$allowedSteps = ['start', 'selectrepo', 'home', 'giturl_public', 'giturl_private', 'env', 'webhook', 'webhook_only', 'done'];
$requestedStep = (string) ($_GET['step'] ?? 'start');
$step = in_array($requestedStep, $allowedSteps, true) ? $requestedStep : 'start';
$installerFinished = !empty($_SESSION['INSTALLER_FINISHED']);
$processHome = (string) (getenv('HOME') ?: (getenv('HOMEDRIVE') . getenv('HOMEPATH')) ?: getenv('USERPROFILE'));
if ($processHome === '') {
    if (function_exists('posix_getpwuid') && function_exists('posix_getuid'))
        $processHome = (string) (posix_getpwuid(posix_getuid())['dir'] ?? '');
}
$home = (string) ($_SESSION['HOME'] ?? $processHome);


$error = $_SESSION['ERROR'] ?? '';
$_SESSION['ERROR'] = '';

function step($s, $error = null)
{
    global $dirs;
    if (!is_null($error)) {
        $_SESSION['ERROR'] = is_array($error) ? implode("\n", $error) : $error;
    }
    header('Location: ' . $dirs['full_url'] . '?step=' . $s);
    exit();
}

function steplink($s)
{
    global $dirs;
    return $dirs['full_url'] . '?step=' . $s;
}

function can_move_installer_to_public(): bool
{
    global $dirs;
    $projectRoot = $dirs['base_dir'];
    $publicDirectory = $projectRoot . DIRECTORY_SEPARATOR . 'public';

    return $dirs['current_dir'] === $projectRoot
        && is_file($projectRoot . DIRECTORY_SEPARATOR . 'artisan')
        && !is_link($projectRoot . DIRECTORY_SEPARATOR . 'artisan')
        && is_writable($projectRoot)
        && is_dir($publicDirectory)
        && !is_link($publicDirectory)
        && is_writable($publicDirectory)
        && is_file($projectRoot . DIRECTORY_SEPARATOR . '.installer-auth.php')
        && !is_link($projectRoot . DIRECTORY_SEPARATOR . '.installer-auth.php')
        && !file_exists($publicDirectory . DIRECTORY_SEPARATOR . 'install.php')
        && !is_link($publicDirectory . DIRECTORY_SEPARATOR . 'install.php')
        && !file_exists($publicDirectory . DIRECTORY_SEPARATOR . '.installer-auth.php')
        && !is_link($publicDirectory . DIRECTORY_SEPARATOR . '.installer-auth.php');
}

function move_installer_to_public(): void
{
    global $dirs, $installerAuthPath;
    if (!can_move_installer_to_public()) {
        step('env', 'The installer cannot be moved safely. Check the Laravel public directory and its permissions.');
    }

    $publicDirectory = $dirs['base_dir'] . DIRECTORY_SEPARATOR . 'public';
    $targetInstaller = $publicDirectory . DIRECTORY_SEPARATOR . 'install.php';
    $targetAuth = $publicDirectory . DIRECTORY_SEPARATOR . '.installer-auth.php';
    if (!is_file($installerAuthPath) || is_link($installerAuthPath)) {
        step('env', 'The installer authentication file is missing or unsafe; it was not moved.');
    }

    $temporaryInstaller = tempnam($publicDirectory, '.installer-move-');
    $temporaryAuth = tempnam($publicDirectory, '.installer-auth-move-');
    if ($temporaryInstaller === false || $temporaryAuth === false) {
        if ($temporaryInstaller !== false && !unlink($temporaryInstaller)) {
            step('env', 'Unable to clean up the temporary installer file.');
        }
        if ($temporaryAuth !== false && !unlink($temporaryAuth)) {
            step('env', 'Unable to clean up the temporary authentication file.');
        }
        step('env', 'Unable to prepare the installer move in the public directory.');
    }

    $installPermissions = fileperms(__FILE__);
    if (
        $installPermissions === false
        || !copy(__FILE__, $temporaryInstaller)
        || !chmod($temporaryInstaller, $installPermissions & 0777)
        || !copy($installerAuthPath, $temporaryAuth)
        || !chmod($temporaryAuth, 0600)
    ) {
        $installerCleaned = unlink($temporaryInstaller);
        $authCleaned = unlink($temporaryAuth);
        step(
            'env',
            $installerCleaned && $authCleaned
            ? 'Unable to securely prepare installer files for moving.'
            : 'Unable to prepare the installer move and clean up temporary files; remove temporary installer/auth files manually.'
        );
    }

    if (!rename($temporaryAuth, $targetAuth)) {
        $installerCleaned = unlink($temporaryInstaller);
        $authCleaned = unlink($temporaryAuth);
        step(
            'env',
            $installerCleaned && $authCleaned
            ? 'Unable to install the authentication file in the public directory.'
            : 'Unable to install the authentication file and clean up temporary files; remove temporary installer/auth files manually.'
        );
    }
    if (!rename($temporaryInstaller, $targetInstaller)) {
        $authRemoved = unlink($targetAuth);
        $installerCleaned = unlink($temporaryInstaller);
        step(
            'env',
            $authRemoved && $installerCleaned
            ? 'Unable to install install.php in the public directory.'
            : 'Unable to finish the installer move and clean up temporary files; remove temporary installer/auth files manually.'
        );
    }

    if (!unlink(__FILE__)) {
        $installerRemoved = unlink($targetInstaller);
        $authRemoved = unlink($targetAuth);
        step(
            'env',
            $installerRemoved && $authRemoved
            ? 'Unable to remove the original install.php; the installer was not moved.'
            : 'Unable to remove the original install.php or clean up the copied files; inspect both directories manually.'
        );
    }

    $authRemovalWarning = '';
    if (!unlink($installerAuthPath)) {
        $authRemovalWarning = ' The original .installer-auth.php could not be removed; delete it manually from the project root.';
    }

    if ($authRemovalWarning !== '') {
        $_SESSION['ERROR'] = 'The installer was moved successfully.' . $authRemovalWarning;
    }
    $targetUrl = rtrim(dirname($dirs['url']), '/') . '/public/install.php';
    if ($targetUrl === '') {
        $targetUrl = '/public/install.php';
    }
    $origin = substr($dirs['full_url'], 0, strlen($dirs['full_url']) - strlen($dirs['url']));
    header('Location: ' . $origin . $targetUrl . '?step=env');
    exit();
}

function exec_or_step(array $cmd, string $step, $message = null, ?string $workingDirectory = null, ?array $environment = null)
{
    if (is_null($message))
        $message = ['Error running command'];
    if (!is_array($message))
        $message = [$message];
    $result = run_command($cmd, $workingDirectory, $environment);
    if ($result['code'] !== 0) {
        step($step, array_merge($message, $result['output']));
    }
}

function get_process_environment(?array $environment): array
{
    $currentEnvironment = getenv();
    $processEnvironment = is_array($currentEnvironment) ? $currentEnvironment : [];
    if ($environment !== null) {
        $processEnvironment = array_replace($processEnvironment, $environment);
    }
    if (PHP_OS_FAMILY !== 'Windows' && ($processEnvironment['PATH'] ?? '') === '') {
        $processEnvironment['PATH'] = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
    }

    return $processEnvironment;
}

function resolve_process_executable(array $arguments, array $environment): array
{
    if (PHP_OS_FAMILY === 'Windows' || $arguments === [] || $arguments[0] === ''
        || str_contains($arguments[0], DIRECTORY_SEPARATOR)) {
        return $arguments;
    }

    foreach (explode(PATH_SEPARATOR, $environment['PATH'] ?? '') as $directory) {
        if ($directory === '') {
            continue;
        }
        $candidate = $directory . DIRECTORY_SEPARATOR . $arguments[0];
        if (is_file($candidate) && is_executable($candidate)) {
            $arguments[0] = $candidate;
            break;
        }
    }

    return $arguments;
}

function get_composer_executable(): string
{
    if (PHP_OS_FAMILY === 'Windows') {
        return 'composer';
    }

    $arguments = resolve_process_executable(['composer'], get_process_environment(null));
    return $arguments[0] === 'composer' ? 'composer' : (realpath($arguments[0]) ?: $arguments[0]);
}

function get_composer_command(string $phpExecutable, array $arguments): array
{
    $composerExecutable = get_composer_executable();
    if (PHP_OS_FAMILY !== 'Windows' && $composerExecutable !== 'composer') {
        return array_merge([$phpExecutable, $composerExecutable], $arguments);
    }

    return array_merge([$composerExecutable], $arguments);
}

function run_command(array $arguments, ?string $workingDirectory = null, ?array $environment = null): array
{
    if (!function_exists('proc_open')) {
        return ['code' => 127, 'output' => ['PHP proc_open is disabled.']];
    }
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['redirect', 1],
    ];
    $processEnvironment = get_process_environment($environment);
    $arguments = resolve_process_executable($arguments, $processEnvironment);
    $process = proc_open($arguments, $descriptors, $pipes, $workingDirectory, $processEnvironment, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        return ['code' => 127, 'output' => ['Unable to start the requested command.']];
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($process);
    $output = preg_split('/\r\n|\r|\n/', trim($output), -1, PREG_SPLIT_NO_EMPTY);

    return ['code' => $code, 'output' => array_map('sanitize_diagnostic', $output)];
}

function sanitize_diagnostic(string $line): string
{
    $line = preg_replace('/(https?:\/\/)[^\/@\s]+:[^\/@\s]+@/i', '$1[redacted]@', $line);
    $line = preg_replace('/(-----BEGIN [^-]*PRIVATE KEY-----).*?(-----END [^-]*PRIVATE KEY-----)/s', '$1[redacted]$2', $line);

    return substr($line, 0, 1000);
}

function get_command_version(array $command): string|false
{
    $result = run_command($command);
    if ($result['code'] === 0) {
        foreach ($result['output'] as $line) {
            if (preg_match('/\d+(\.\d+)+(-?[0-9A-Za-z-]+(\.[0-9A-Za-z-]+)*)?(\+[0-9A-Za-z-]+)?/', $line, $matches)) {
                return strtolower($matches[0]);
            }
        }
    }
    return false;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars($_SESSION['CSRF_TOKEN'], ENT_QUOTES, 'UTF-8') . '" />';
}

function is_secure_request(): bool
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $port = (string) ($_SERVER['SERVER_PORT'] ?? '');
    return $https || $port === '443';
}

function has_frontend_build(string $directory): bool
{
    $packageFile = $directory . '/package.json';
    if (is_link($packageFile)) {
        throw new RuntimeException('Refusing to follow a symbolic link at package.json.');
    }
    if (!is_file($packageFile)) {
        return false;
    }

    $package = json_decode((string) file_get_contents($packageFile), true);
    if (!is_array($package)) {
        throw new RuntimeException('package.json must contain valid JSON.');
    }
    return is_array($package) && isset($package['scripts']['build']) && is_string($package['scripts']['build']);
}

function sensitive_tracked_paths(array $paths): array
{
    return array_values(array_filter($paths, static function (string $path): bool {
        if ($path === '.env' || str_starts_with($path, '.env.') && $path !== '.env.example') {
            return true;
        }
        foreach (['storage/', 'bootstrap/cache/'] as $directory) {
            if (str_starts_with($path, $directory) && basename($path) !== '.gitignore') {
                return true;
            }
        }
        return false;
    }));
}

function git_ssh_environment(string $home): array
{
    $sshDirectory = realpath($home . '/.ssh');
    $privateKey = realpath($home . '/.ssh/deploy-git');
    $knownHosts = realpath($home . '/.ssh/known_hosts');
    $keyPermissions = $privateKey === false ? false : fileperms($privateKey);
    if (
        $sshDirectory === false || $privateKey === false || $knownHosts === false
        || !is_file($privateKey) || !is_file($knownHosts)
        || is_link($home . '/.ssh') || is_link($home . '/.ssh/deploy-git') || is_link($home . '/.ssh/known_hosts')
        || !str_starts_with($privateKey, $sshDirectory . DIRECTORY_SEPARATOR)
        || !str_starts_with($knownHosts, $sshDirectory . DIRECTORY_SEPARATOR)
        || $keyPermissions === false || ($keyPermissions & 0077) !== 0
    ) {
        return [];
    }

    $hostKey = run_command(['ssh-keygen', '-F', 'github.com'], $home);
    if ($hostKey['code'] !== 0) {
        return [];
    }

    return [
        'GIT_SSH_COMMAND' => 'ssh -i ' . escapeshellarg($privateKey)
            . ' -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=' . escapeshellarg($knownHosts),
    ];
}

if (!function_exists('get_php_executable')) {
    function get_php_executable()
    {
        $tryVersions = [
            'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'php' . PHP_MAJOR_VERSION,
            'php'
        ];

        foreach ($tryVersions as $phpExe) {
            if (PHP_OS_FAMILY === 'Windows') {
                $result = run_command(['where', $phpExe]);
            } else {
                $result = run_command(['which', $phpExe]);
            }
            if ($result['code'] === 0 && !empty($result['output'])) {
                foreach ($result['output'] as $phpPath) {
                    $phpVer = get_command_version([$phpPath, '--version']);
                    if ($phpVer == PHP_VERSION) {
                        return $phpPath;
                    }
                }
            }
        }
        return 'php';
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && !hash_equals($_SESSION['CSRF_TOKEN'], (string) ($_POST['_csrf'] ?? ''))
) {
    http_response_code(403);
    exit('The request could not be verified. Reload the installer and try again.');
}
$installerAuthPath = __DIR__ . DIRECTORY_SEPARATOR . '.installer-auth.php';
$installerAuthPrefix = "<?php\nif (!defined('INSTALLER_AUTH_READ')) {\n    http_response_code(404);\n    exit;\n}\n__halt_compiler();\n";
$installerPasswordHash = null;
if (is_link($installerAuthPath) || file_exists($installerAuthPath) && !is_file($installerAuthPath)) {
    http_response_code(503);
    exit('The installer authentication file is not a regular file. Remove it manually before continuing.');
}
if (is_file($installerAuthPath)) {
    if ((stat($installerAuthPath)['nlink'] ?? 0) > 1 || !chmod($installerAuthPath, 0600)) {
        http_response_code(503);
        exit('The installer authentication file permissions could not be secured.');
    }
    $authFileContents = file_get_contents($installerAuthPath);
    if ($authFileContents === false || !str_starts_with($authFileContents, $installerAuthPrefix)) {
        http_response_code(503);
        exit('The installer authentication file is invalid. Remove it manually before continuing.');
    }
    $storedHash = substr($authFileContents, strlen($installerAuthPrefix));
    $hashLine = rtrim($storedHash, "\r\n");
    if ($storedHash !== $hashLine . PHP_EOL || password_get_info($hashLine)['algoName'] === 'unknown') {
        http_response_code(503);
        exit('The installer authentication file is invalid. Remove it manually before continuing.');
    }
    $installerPasswordHash = $hashLine;
}
$installerAuthRevoked = false;
if (
    !empty($_SESSION['INSTALLER_AUTHORIZED'])
    && ($installerPasswordHash === null
        || !isset($_SESSION['INSTALLER_AUTH_FINGERPRINT'])
        || !hash_equals($_SESSION['INSTALLER_AUTH_FINGERPRINT'], hash('sha256', $installerPasswordHash)))
) {
    unset($_SESSION['INSTALLER_AUTHORIZED'], $_SESSION['INSTALLER_AUTH_FINGERPRINT'], $_SESSION['CSRF_TOKEN']);
    session_regenerate_id(true);
    $_SESSION['CSRF_TOKEN'] = bin2hex(random_bytes(32));
    $installerAuthRevoked = true;
}
if (empty($_SESSION['INSTALLER_AUTHORIZED'])) {
    if (($_SESSION['INSTALLER_LOGIN_BLOCKED_UNTIL'] ?? 0) > time()) {
        http_response_code(429);
        exit('Too many failed installer logins. Try again later.');
    }
    $authError = $installerAuthRevoked
        ? ($installerPasswordHash === null
            ? 'The previous session was revoked. Set a new password to continue.'
            : 'The previous session was revoked. Sign in again to continue.')
        : '';
    $setupPassword = $installerPasswordHash === null;
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && in_array($_POST['action'] ?? '', ['installer_setup', 'installer_login'], true)
    ) {
        if (!is_secure_request()) {
            http_response_code(400);
            exit('Use HTTPS to authenticate to the installer.');
        }
        $action = (string) $_POST['action'];
        $password = (string) ($_POST['installer_password'] ?? '');
        if ($setupPassword && $action === 'installer_setup') {
            $confirmation = (string) ($_POST['installer_password_confirmation'] ?? '');
            if (strlen($password) < 8 || !hash_equals($password, $confirmation)) {
                $authError = 'Choose a password with at least 8 characters and enter it the same way twice.';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $previousUmask = umask(0077);
                try {
                    $handle = fopen($installerAuthPath, 'x');
                } finally {
                    umask($previousUmask);
                }
                if ($handle === false) {
                    if (file_exists($installerAuthPath) || is_link($installerAuthPath)) {
                        http_response_code(409);
                        exit('Installer setup has already started in another session. Reload the page to sign in.');
                    }
                    http_response_code(500);
                    exit('Unable to create the installer authentication file. Check directory permissions.');
                }
                $authFileContents = $installerAuthPrefix . $hash . PHP_EOL;
                $stored = fwrite($handle, $authFileContents) === strlen($authFileContents) && fflush($handle);
                $closed = fclose($handle);
                if (!$stored || !$closed || !chmod($installerAuthPath, 0600)) {
                    unlink($installerAuthPath);
                    http_response_code(500);
                    exit('Unable to securely save installer authentication. Check directory permissions.');
                }
                session_regenerate_id(true);
                $_SESSION['INSTALLER_AUTHORIZED'] = true;
                $_SESSION['INSTALLER_AUTH_FINGERPRINT'] = hash('sha256', $hash);
                $_SESSION['CSRF_TOKEN'] = bin2hex(random_bytes(32));
                header('Location: ' . $dirs['full_url']);
                exit();
            }
        } elseif (
            !$setupPassword && $action === 'installer_login'
            && password_verify($password, $installerPasswordHash)
        ) {
            session_regenerate_id(true);
            $_SESSION['INSTALLER_AUTHORIZED'] = true;
            $_SESSION['INSTALLER_AUTH_FINGERPRINT'] = hash('sha256', $installerPasswordHash);
            $_SESSION['CSRF_TOKEN'] = bin2hex(random_bytes(32));
            $_SESSION['INSTALLER_LOGIN_FAILURES'] = 0;
            unset($_SESSION['INSTALLER_LOGIN_BLOCKED_UNTIL']);
            header('Location: ' . $dirs['full_url']);
            exit();
        } else {
            $_SESSION['INSTALLER_LOGIN_FAILURES'] = ($_SESSION['INSTALLER_LOGIN_FAILURES'] ?? 0) + 1;
            if ($_SESSION['INSTALLER_LOGIN_FAILURES'] >= 5) {
                $_SESSION['INSTALLER_LOGIN_BLOCKED_UNTIL'] = time() + 300;
            }
            $authError = 'The installer password is incorrect.';
        }
    }
    http_response_code($setupPassword ? 200 : 401);
    $formAction = $setupPassword ? 'installer_setup' : 'installer_login';
    $formHeading = $setupPassword ? 'Set installer password' : 'Installer authorization';
    $formDescription = $setupPassword
        ? 'Set a password of at least 8 characters. The first visitor to this page can claim the installer.'
        : 'Enter the installer password. HTTPS is required.';
    ?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= htmlspecialchars($formHeading, ENT_QUOTES, 'UTF-8') ?></title>
        <link href="https://fonts.bunny.net/css?family=inter:400,600" rel="stylesheet">
        <script src="https://cdn.tailwindcss.com"></script>
        <style>
            body {
                font-family: 'Inter', sans-serif;
            }
        </style>
    </head>

    <body class="bg-gray-100 flex items-center justify-center min-h-screen">
        <main class="bg-white p-8 m-8 rounded shadow-md w-4/5 max-w-xl">
            <h1 class="text-2xl font-semibold text-gray-800 mb-6"><?= htmlspecialchars($formHeading, ENT_QUOTES, 'UTF-8') ?>
            </h1>
            <p class="text-gray-800 mb-4"><?= htmlspecialchars($formDescription, ENT_QUOTES, 'UTF-8') ?></p>
            <?php if ($authError !== ''): ?>
                <p class="text-red-600 font-semibold mb-4" role="alert"><?= htmlspecialchars($authError, ENT_QUOTES, 'UTF-8') ?>
                </p>
            <?php endif; ?>
            <form method="POST" class="space-y-4">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= htmlspecialchars($formAction, ENT_QUOTES, 'UTF-8') ?>">
                <div>
                    <label class="block text-sm font-medium text-gray-700"
                        for="installer_password"><?= $setupPassword ? 'New installer password' : 'Installer password' ?></label>
                    <input
                        class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200"
                        type="password" id="installer_password" name="installer_password" required minlength="8"
                        autocomplete="<?= $setupPassword ? 'new-password' : 'current-password' ?>">
                </div>
                <?php if ($setupPassword): ?>
                    <div>
                        <label class="block text-sm font-medium text-gray-700" for="installer_password_confirmation">Confirm
                            installer password</label>
                        <input
                            class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200"
                            type="password" id="installer_password_confirmation" name="installer_password_confirmation" required
                            minlength="8" autocomplete="new-password">
                    </div>
                <?php endif; ?>
                <button
                    class="w-full bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200"
                    type="submit">Continue</button>
            </form>
        </main>
    </body>

    </html>
    <?php
    exit();
}
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['createkey', 'clone', 'show_env', 'skip_env', 'setenv', 'install', 'create_deploy_file', 'move_installer_to_public'], true)
    && !is_secure_request()
) {
    http_response_code(400);
    exit('Use HTTPS for installer actions that handle credentials or change files.');
}

switch ($_POST['action'] ?? '') {
    case 'selectrepotype':
        step('selectrepo');
        break;
    case 'move_installer_to_public':
        move_installer_to_public();
        break;
    case 'setrepotype':
        $type = $_POST['type'] ?? '';
        if (!in_array($type, ['public', 'private'], true)) {
            step('start', 'Please provide a valid repository type.');
        }
        $_SESSION['REPOTYPE'] = $type;
        switch ($type) {
            case 'public':
                step('giturl_public');
                break;
            case 'private':
                $status_check = status_check();
                if ($status_check['ssh']['status'])
                    step('home');
                else
                    step('giturl_private', 'SSH not available, private repo might not work!');
                break;
        }
        step('start', 'Please provide repository type');
        break;
    case 'createkey':
        $home = trim((string) ($_POST['home'] ?? ''));
        $resolvedHome = realpath($home);
        $allowedHome = realpath($processHome);
        if ($home !== '' && $resolvedHome !== false && $resolvedHome === $allowedHome && is_dir($resolvedHome) && is_writable($resolvedHome)) {
            $home = $resolvedHome;
            $_SESSION['HOME'] = $home;
            $ssh = $home . '/.ssh';
            if (is_link($ssh)) {
                step('start', 'Refusing to use a symbolic link for the SSH directory.');
            }
            if (!is_dir($ssh) && !mkdir($ssh, 0700, true) && !is_dir($ssh)) {
                step('start', 'Unable to create the SSH directory.');
            }
            if (!chmod($ssh, 0700)) {
                step('start', 'Unable to set safe permissions on the SSH directory.');
            }
            if (!is_file($ssh . '/deploy-git.pub')) {
                exec_or_step(['ssh-keygen', '-f', $ssh . '/deploy-git', '-N', ''], 'start', 'Error generating SSH key');
            }
            if (is_link($ssh . '/deploy-git') || is_link($ssh . '/deploy-git.pub') || is_link($ssh . '/known_hosts')) {
                step('start', 'Refusing symbolic links in the SSH deployment-key files.');
            }
            $knownHostsPath = $ssh . '/known_hosts';
            $knownHost = is_file($knownHostsPath) ? run_command(['ssh-keygen', '-F', 'github.com'], $home) : ['code' => 1];
            $_SESSION['SSH_HOST_KEY_WARNING'] = $knownHost['code'] !== 0;
            if (
                !chmod($ssh . '/deploy-git', 0600)
                || is_file($knownHostsPath) && !chmod($knownHostsPath, 0600)
            ) {
                step('start', 'Unable to set safe permissions on the SSH key files.');
            }
            step('giturl_private');
        } else
            step('start', 'Invalid or non-writable home path.');
        break;
    case 'clone':
        $url = trim((string) ($_POST['url'] ?? ''));
        $branch = trim((string) ($_POST['branch'] ?? ''));
        $repoPattern = ($_SESSION['REPOTYPE'] ?? '') === 'private'
            ? '/\Agit@github\.com:[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+(?:\.git)?\z/'
            : '/\Ahttps:\/\/github\.com\/[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+(?:\.git)?\/?\z/';
        if (
            preg_match($repoPattern, $url) === 1 && preg_match('/\A[A-Za-z0-9._\/-]{1,200}\z/', $branch) === 1
            && !str_contains($branch, '..') && !str_starts_with($branch, '-')
        ) {
            $_SESSION['URL'] = $url;
            $_SESSION['BRANCH'] = $branch;
            $gitEnvironment = [];
            if (($_SESSION['REPOTYPE'] ?? '') === 'private') {
                $gitEnvironment = git_ssh_environment((string) $home);
                if ($gitEnvironment === []) {
                    step('giturl_private', 'A deployment key and verified GitHub host key are required before fetching a private repository.');
                }
            }
            exec_or_step(['git', 'init'], $step, 'Unable to initialize the repository.', $base_dir);
            $remote = run_command(['git', 'remote', 'get-url', 'origin'], $base_dir);
            if ($remote['code'] === 0) {
                exec_or_step(['git', 'remote', 'set-url', 'origin', $url], $step, 'Unable to configure the repository remote.', $base_dir);
            } else {
                exec_or_step(['git', 'remote', 'add', 'origin', $url], $step, 'Unable to configure the repository remote.', $base_dir);
            }
            $localHead = run_command(['git', 'rev-parse', '--verify', 'HEAD'], $base_dir);
            exec_or_step(['git', 'fetch', '--no-tags', 'origin', 'refs/heads/' . $branch], $step, 'Unable to fetch the configured branch.', $base_dir, $gitEnvironment);
            if ($localHead['code'] === 0) {
                $isAncestor = run_command(['git', 'merge-base', '--is-ancestor', trim(implode('', $localHead['output'])), 'FETCH_HEAD'], $base_dir);
                if ($isAncestor['code'] !== 0) {
                    step($step, 'The local commit is not an ancestor of the configured remote branch. Resolve local commits before continuing.');
                }
            }
            $currentSensitive = run_command(['git', 'ls-files', '--', '.env', '.env.*', 'storage', 'bootstrap/cache'], $base_dir);
            $targetSensitive = run_command(['git', 'ls-tree', '-r', '--name-only', 'FETCH_HEAD', '--', '.env', '.env.*', 'storage', 'bootstrap/cache'], $base_dir);
            if (
                $currentSensitive['code'] !== 0 || sensitive_tracked_paths($currentSensitive['output']) !== []
                || $targetSensitive['code'] !== 0 || sensitive_tracked_paths($targetSensitive['output']) !== []
            ) {
                step($step, 'The repository tracks environment, persistent storage, or generated cache files. Refusing to overwrite them.');
            }
            $publicPrefix = $public_dir === $base_dir ? '' : ltrim(substr($public_dir, strlen($base_dir)), DIRECTORY_SEPARATOR);
            if ($publicPrefix === '..' || str_starts_with($publicPrefix, '..' . DIRECTORY_SEPARATOR)) {
                step($step, 'The detected public directory is outside the project root.');
            }
            $endpointPrefix = $publicPrefix === '' ? '' : $publicPrefix . '/';
            $managedPaths = array_merge(
                ['.deploy.lock', '.deploy-history.jsonl'],
                [$endpointPrefix . 'deploy.php', $endpointPrefix . 'install.php', $endpointPrefix . '.installer-auth.php'],
                $public_dir === $base_dir
                ? ['public/deploy.php', 'public/install.php', 'public/.installer-auth.php']
                : []
            );
            $currentManagedFiles = run_command(array_merge(['git', 'ls-files', '--'], $managedPaths), $base_dir);
            $targetManagedFiles = run_command(array_merge(['git', 'ls-tree', '-r', '--name-only', 'FETCH_HEAD', '--'], $managedPaths), $base_dir);
            if (
                $currentManagedFiles['code'] !== 0 || $currentManagedFiles['output'] !== []
                || $targetManagedFiles['code'] !== 0 || $targetManagedFiles['output'] !== []
            ) {
                step($step, 'The repository contains a path reserved for installer or deployment state.');
            }
            exec_or_step(['git', 'checkout', '-B', $branch, 'FETCH_HEAD'], $step, 'Unable to check out the configured branch without overwriting local files.', $base_dir);
            foreach (['composer.json', 'composer.lock', 'artisan'] as $requiredFile) {
                if (!is_file($base_dir . '/' . $requiredFile) || is_link($base_dir . '/' . $requiredFile)) {
                    step($step, 'The repository must contain regular composer.json, composer.lock, and artisan files.');
                }
            }
            $trackedEnvironment = run_command(['git', 'ls-files', '--', '.env', '.env.*'], $base_dir);
            if ($trackedEnvironment['code'] !== 0 || sensitive_tracked_paths($trackedEnvironment['output']) !== []) {
                step($step, 'Remove committed environment files other than .env.example before deployment.');
            }
            $frontendBuild = false;
            try {
                $frontendBuild = has_frontend_build($base_dir);
            } catch (RuntimeException $exception) {
                step($step, $exception->getMessage());
            }
            if ($frontendBuild && (!is_file($base_dir . '/package-lock.json') || is_link($base_dir . '/package-lock.json'))) {
                step($step, 'Commit package-lock.json when the project defines a frontend build script.');
            }
            step('env');
        } else {
            step($step, 'Invalid GitHub repository URL or branch name.');
        }
        break;
    case 'show_env':
        chdir($base_dir);
        if (is_link('.env') || !is_file('.env')) {
            step('env', 'A regular .env file is not available to display.');
        }
        $_SESSION['ENV_EDIT_CONFIRMED_UNTIL'] = time() + 300;
        step('env');
        break;
    case 'skip_env':
    case 'setenv':
        $skipEnvEdit = ($_POST['action'] ?? '') === 'skip_env';
        if ($skipEnvEdit || isset($_POST['env'])) {
            set_time_limit(600);
            chdir($base_dir);
            if (is_link('./.env')) {
                step('env', 'Refusing to read or overwrite a symbolic link at .env.');
            }
            $hadExistingEnv = is_file('./.env');
            if ($skipEnvEdit) {
                if (!$hadExistingEnv) {
                    step('env', 'Skipping .env editing is only available when an existing .env file is present.');
                }
                unset($_SESSION['ENV_EDIT_CONFIRMED_UNTIL'], $_SESSION['ENV_EDIT_FILE_HASH']);
            } elseif ($hadExistingEnv) {
                if (
                    ($_SESSION['ENV_EDIT_CONFIRMED_UNTIL'] ?? 0) < time()
                    || !isset($_SESSION['ENV_EDIT_FILE_HASH'])
                ) {
                    unset($_SESSION['ENV_EDIT_CONFIRMED_UNTIL'], $_SESSION['ENV_EDIT_FILE_HASH']);
                    step('env', 'Confirm the existing .env file before editing it.');
                }
                $existingEnv = file_get_contents('./.env');
                if ($existingEnv === false) {
                    step('env', 'Unable to read the existing environment file.');
                }
                if (!hash_equals((string) $_SESSION['ENV_EDIT_FILE_HASH'], hash('sha256', $existingEnv))) {
                    unset($_SESSION['ENV_EDIT_CONFIRMED_UNTIL'], $_SESSION['ENV_EDIT_FILE_HASH']);
                    step('env', 'The .env file changed after it was displayed. Review it again before saving.');
                }
                $env = (string) $_POST['env'];
                if (preg_match('/^APP_KEY=(.*)$/m', $existingEnv, $keyMatch) === 1) {
                    $appKeyLine = 'APP_KEY=' . $keyMatch[1];
                    if (preg_match('/^APP_KEY=.*$/m', $env) === 1) {
                        $env = preg_replace_callback(
                            '/^APP_KEY=.*$/m',
                            static fn(array $matches): string => $matches[0] === $appKeyLine ? $matches[0] : $appKeyLine,
                            $env
                        );
                    } else {
                        $env = rtrim($env) . PHP_EOL . $appKeyLine . PHP_EOL;
                    }
                }
                if (file_put_contents('./.env', $env, LOCK_EX) === false) {
                    step('env', 'Unable to save the environment file.');
                }
                if (!chmod('./.env', 0600)) {
                    step('env', 'Unable to set safe permissions on the environment file.');
                }
                unset($_SESSION['ENV_EDIT_CONFIRMED_UNTIL'], $_SESSION['ENV_EDIT_FILE_HASH']);
            } else {
                $env = (string) $_POST['env'];
                $env = change_or_add('/^APP_KEY=.*$/m', 'APP_KEY=', $env);
                if (file_put_contents('./.env', $env, LOCK_EX) === false) {
                    step('env', 'Unable to write the environment file.');
                }
                if (!chmod('./.env', 0600)) {
                    step('env', 'Unable to set safe permissions on the environment file.');
                }
            }
            $composerEnvironment = $home === '' ? null : ['HOME' => $home];
            exec_or_step(
                get_composer_command(get_php_executable(), ['install', '--no-dev', '--optimize-autoloader']),
                'env',
                'Composer dependency installation failed.',
                $base_dir,
                $composerEnvironment
            );
            $frontendBuild = false;
            try {
                $frontendBuild = has_frontend_build($base_dir);
            } catch (RuntimeException $exception) {
                step('env', $exception->getMessage());
            }
            if ($frontendBuild) {
                if (!is_file($base_dir . '/package-lock.json') || is_link($base_dir . '/package-lock.json')) {
                    step('env', 'A regular package-lock.json is required when the project defines a frontend build script.');
                }
                exec_or_step(['npm', 'ci'], 'env', 'Frontend dependency installation failed.', $base_dir);
            }
            $appKey = '';
            if (!$hadExistingEnv && preg_match('/^APP_KEY=(.*)$/m', (string) file_get_contents('./.env'), $keyMatch) === 1) {
                $appKey = trim($keyMatch[1]);
            }
            if (!$hadExistingEnv && $appKey === '') {
                exec_or_step([get_php_executable(), 'artisan', 'key:generate'], 'env', null, $base_dir);
            }
            $_SESSION['GENERATE_DEPLOYFILE'] = true;
            step('webhook');
        } else {
            step('env', 'Missing text!');
        }
        break;
    case 'install':
        set_time_limit(600);
        if ($dirs['htaccess_needed']) {
            $htaccessDirectory = $dirs['is_in_public'] ? $base_dir : $public_dir;
            $htaccessPath = $htaccessDirectory . '/.htaccess';
            if (is_link($htaccessPath)) {
                step('webhook', 'Refusing to overwrite a symbolic link at .htaccess.');
            }
            if (file_exists($htaccessPath)) {
                $_SESSION['EXISTING_HTACCESS_PRESERVED'] = true;
            } elseif (file_put_contents($htaccessPath, htaccess_file($dirs['webroot']), LOCK_EX) === false) {
                step('webhook', 'Unable to write the Apache routing file. Configure the web server manually.');
            }
        }
        chdir($base_dir);
        $phpExe = get_php_executable();

        exec_or_step([$phpExe, 'artisan', 'storage:link'], 'webhook', null, $base_dir);
        exec_or_step([$phpExe, 'artisan', 'migrate', '--force'], 'webhook', null, $base_dir);
        exec_or_step([$phpExe, 'artisan', 'optimize'], 'webhook', null, $base_dir);
        $frontendBuild = false;
        try {
            $frontendBuild = has_frontend_build($base_dir);
        } catch (RuntimeException $exception) {
            step('webhook', $exception->getMessage());
        }
        if ($frontendBuild) {
            exec_or_step(['npm', 'run', 'build'], 'webhook', null, $base_dir);
        }
        $_SESSION['INSTALLER_FINISHED'] = true;
        step('done');
        break;
    case 'create_deploy_file':
        $_SESSION['GENERATE_DEPLOYFILE'] = true;
        step('webhook_only');
        break;
    case 'deleteinstall':
        if (empty($_SESSION['INSTALLER_FINISHED'])) {
            http_response_code(403);
            exit('Complete the installation before deleting the installer.');
        }
        if (!unlink(__FILE__)) {
            http_response_code(500);
            exit('Unable to delete install.php. Remove it manually if you want to finish.');
        }
        if (is_file($installerAuthPath) && !unlink($installerAuthPath)) {
            http_response_code(500);
            exit('install.php was deleted, but .installer-auth.php could not be removed. Delete it manually.');
        }
        header('Location: ' . $dirs['full_webroot']);
        exit();
}

switch ($step) {
    case 'start':
        $status_check = status_check();
        $status_total = array_reduce($status_check, function ($carry, $item) {
            return $carry && ($item['status'] === true || $item['optional']);
        }, true);
        break;
    case 'selectrepo':
        $type = 'public';
        $status_check = status_check();
        $private_warning = !$status_check['ssh']['status'];
        $output = '';
        chdir($base_dir);
        $remote = run_command(['git', 'remote', 'get-url', 'origin'], $base_dir);
        if ($remote['code'] === 0 && !empty($remote['output'])) {
            $remoteUrl = $remote['output'][0];
            if (str_starts_with($remoteUrl, 'git@github.com:'))
                $type = 'private';
            $_SESSION['URL'] = $remoteUrl;
        }
        $branch = run_command(['git', 'branch', '--show-current'], $base_dir);
        if ($branch['code'] === 0 && !empty($branch['output'])) {
            $_SESSION['BRANCH'] = $branch['output'][0];
        }
        break;
    case 'giturl_private':
        if (is_file($home . '/.ssh/deploy-git.pub')) {
            $key = file_get_contents($home . '/.ssh/deploy-git.pub');
            $_SESSION['SSHKEY'] = $key;
        } else {
            $error = $error ?: 'Key not found!';
            $key = 'Key not found!';
        }
        $status_check = status_check();
        $nohome = !$status_check['ssh']['status'];
        $sshHostKeyWarning = !empty($_SESSION['SSH_HOST_KEY_WARNING']);
        break;
    case 'env':
        chdir($base_dir);
        if (is_link('.env') || is_link('.env.example')) {
            step('start', 'Refusing symbolic links for environment configuration files.');
        }
        $envExists = is_file('.env');
        $envEditConfirmed = $envExists && ($_SESSION['ENV_EDIT_CONFIRMED_UNTIL'] ?? 0) >= time();
        $env = '';
        if (!$envExists) {
            if (is_file('.env.example')) {
                $env = file_get_contents('.env.example');
            }
            $env = change_or_add('/APP_DEBUG=.*/', 'APP_DEBUG=false', $env);
            $env = change_or_add('/APP_URL=.*/', 'APP_URL=' . $dirs['full_webroot'], $env);
            $env = change_or_add('/ASSET_URL=.*/', 'ASSET_URL=' . $dirs['full_webroot'], $env);
            $env = change_or_add('/APP_ENV=.*/', 'APP_ENV=production', $env);
            $env = change_or_add('/LOG_LEVEL=.*/', 'LOG_LEVEL=critical', $env);
            $env = change_or_add('/^APP_KEY=.*$/m', 'APP_KEY=', (string) $env);
        } elseif ($envEditConfirmed) {
            $env = file_get_contents('.env');
            if ($env === false) {
                step('env', 'Unable to read the existing environment file.');
            }
            $_SESSION['ENV_EDIT_FILE_HASH'] = hash('sha256', $env);
            $env = preg_replace('/^APP_KEY=.*$/m', 'APP_KEY=********', $env);
            header('Cache-Control: no-store, private');
            header('Pragma: no-cache');
        } else {
            unset($_SESSION['ENV_EDIT_CONFIRMED_UNTIL'], $_SESSION['ENV_EDIT_FILE_HASH']);
        }
        break;

    case 'webhook':
    case 'webhook_only':
        $deployPath = $public_dir . '/deploy.php';
        if (is_link($deployPath)) {
            step('start', 'Refusing to overwrite a symbolic link at deploy.php.');
        }
        $token = null;
        if (is_file($deployPath)) {
            $existingDeploy = file_get_contents($deployPath);
            if (
                $existingDeploy === false
                || preg_match("/define\\('DEPLOYSECRET', '([A-Z0-9-]{25,40})'\\);/", $existingDeploy, $matches) !== 1
            ) {
                step('start', 'An existing deploy.php could not be verified and was not overwritten.');
            }
            $token = $matches[1];
        }
        if (!empty($_SESSION['GENERATE_DEPLOYFILE'])) {
            $token ??= generateToken();
            $temporaryPath = tempnam($public_dir, '.deploy-');
            if ($temporaryPath === false) {
                step('start', 'Unable to create the deployment endpoint.');
            }
            try {
                $generatedDeployfile = deployfile($token);
            } catch (RuntimeException $exception) {
                @unlink($temporaryPath);
                step('start', $exception->getMessage());
            }
            if (file_put_contents($temporaryPath, $generatedDeployfile, LOCK_EX) === false || !chmod($temporaryPath, 0600)) {
                @unlink($temporaryPath);
                step('start', 'Unable to securely write the deployment endpoint.');
            }
            if (!rename($temporaryPath, $deployPath)) {
                @unlink($temporaryPath);
                step('start', 'Unable to install the deployment endpoint.');
            }
            $_SESSION['GENERATE_DEPLOYFILE'] = false;
        }
        if ($token === null) {
            step('start', 'No generated deploy.php was found. Complete the installer first.');
        }
        if ($step === 'webhook_only') {
            $_SESSION['INSTALLER_FINISHED'] = true;
        }
        break;
}

function change_or_add($pattern, $replacement, $subject)
{
    if (preg_match($pattern, $subject)) {
        return preg_replace($pattern, $replacement, $subject);
    } else {
        return $subject . PHP_EOL . $replacement;
    }
}


function generateToken()
{
    $chars = "ABCDEFGHJKLMNPQRSTUVWXYZ123456789";
    $token = "";
    for ($i = 0; $i < 25; $i++) {
        $token .= substr($chars, random_int(0, strlen($chars) - 1), 1);
    }
    return implode('-', str_split($token, 5));
}



$left = '<svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6 inline" width="1.5rem" height="1.5rem" fill="currentColor" viewBox="0 0 256 256"><path d="M165.66,202.34a8,8,0,0,1-11.32,11.32l-80-80a8,8,0,0,1,0-11.32l80-80a8,8,0,0,1,11.32,11.32L91.31,128Z"></path></svg>';
$right = '<svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6 inline" width="1.5rem" height="1.5rem" fill="currentColor" viewBox="0 0 256 256"><path d="M181.66,133.66l-80,80a8,8,0,0,1-11.32-11.32L164.69,128,90.34,53.66a8,8,0,0,1,11.32-11.32l80,80A8,8,0,0,1,181.66,133.66Z"></path></svg>';


?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Installation</title>

    <!-- Bunny Fonts: Inter -->
    <link href="https://fonts.bunny.net/css?family=inter:400,600" rel="stylesheet" />

    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>

    <style>
        body {
            font-family: 'Inter', sans-serif;
        }

        .bordered-table th,
        .bordered-table td {
            border: 1px solid #d1d5db;
            /* Tailwind's gray-300 */
            padding: 0.5rem 1rem;
            /* Tailwind's px-4 py-2 */
        }
    </style>
</head>

<body class="bg-gray-100 flex items-center justify-center min-h-screen">

    <div class="bg-white p-8 m-8 rounded shadow-md w-4/5">
        <h1 class="text-2xl font-semibold text-gray-800 mb-6">Laravel automatic installation and deploy</h1>
        <?php if ($error): ?>
            <h2 class="text-lg font-semibold text-red-600 mb-6">
                <?= nl2br(htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8')) ?>
            </h2>
        <?php endif; ?>
        <?php if ($step === 'start'): ?>
            <div class="text-gray-800 mb-4">This tool tries to install an automatic deployment solution for your GitHub
                repository with a Laravel app. Please follow the steps.</div>
            <form action="" method="POST" class="space-y-4">
                <?= csrf_field() ?>
                <div>
                    <table class="bordered-table w-full">
                        <thead>
                            <tr>
                                <th class="text-left">Check</th>
                                <th class="text-left">Required</th>
                                <th class="text-left">Current</th>
                                <th class="text-left">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($status_check as $c): ?>
                                <tr>
                                    <td><?= nl2br(htmlspecialchars($c['check'])) ?></td>
                                    <td><?= htmlspecialchars($c['require']) ?></td>
                                    <td><?= htmlspecialchars($c['current']) ?></td>
                                    <td><?= $c['status'] === true ?
                                        '<span class="text-green-600 font-bold">OK</span>' :
                                        ($c['status'] === false ?
                                            ($c['optional'] ? '<span class="text-yellow-600 font-bold">NOT AVAILABLE</span>' : '<span class="text-red-600 font-bold">NOT OK</span>') :
                                            '<span class="text-yellow-600 font-bold">' . $c['status'] . '</span>') ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($status_total): ?>
                    <div class="flex gap-2">
                        <button type="submit" name="action" value="create_deploy_file"
                            class="w-1/4 bg-teal-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-teal-800 transition duration-200">
                            Just create deploy file
                        </button>
                        <button type="submit" name="action" value="selectrepotype"
                            class="w-3/4 bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                            Continue <?= $right ?>
                        </button>
                    </div>
                <?php else: ?>
                    <div class="text-red-600 font-bold"> Some requirements are not met. Please check the above table.</div>
                    <div class="flex gap-2">
                        <div class="w-1/4 bg-gray-400 text-white text-center font-semibold py-2 px-4 rounded">
                            Just create deploy file
                        </div>
                        <div class="w-3/4 bg-gray-400 text-white text-center font-semibold py-2 px-4 rounded">
                            Continue <?= $right ?>
                        </div>
                    </div>
                <?php endif; ?>
            </form>
        <?php elseif ($step === 'selectrepo'): ?>
            <div class="text-gray-800 mb-4">This tool tries to install an automatic deployment solution for your GitHub
                repository with a Laravel app. Please follow the steps.</div>
            <form action="" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="setrepotype" />
                <?= csrf_field() ?>
                <div>
                    <label for="type" class="block text-sm font-medium text-gray-700">What kind of GitHub repository to
                        use?</label>
                    <select id="type" name="type" required
                        class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200">
                        <option value="public" <?= $type != 'private' ? 'selected' : '' ?>>Public (https://github.com/...)
                        </option>
                        <option value="private" <?= $type == 'private' ? 'selected' : '' ?>>Private (git@github.com:...)
                            <?php if ($private_warning): ?>
                                - Warning: SSH not available, private repo might not work!
                            <?php endif; ?>
                        </option>
                    </select>
                </div>
                <div class="flex gap-2">
                    <a href="<?= steplink('start') ?>"
                        class="w-1/4 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                        <?= $left ?> Back
                    </a>
                    <button type="submit"
                        class="w-3/4 bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                        Continue <?= $right ?>
                    </button>
                </div>
            </form>
        <?php elseif ($step === 'home'): ?>
            <div class="text-gray-800 mb-4">To use a private GitHub repository a SSH key must be generated. Please verify
                your home directory (this is where the .ssh folder is saved - not your webroot)</div>
            <form action="" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="createkey" />
                <?= csrf_field() ?>
                <div>
                    <label for="home" class="block text-sm font-medium text-gray-700">Home directory</label>
                    <input type="text" id="home" name="home" required
                        class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200"
                        value="<?= htmlspecialchars((string) $home, ENT_QUOTES, 'UTF-8') ?>" />
                </div>
                <div class="flex gap-2">
                    <a href="<?= steplink('selectrepo') ?>"
                        class="w-1/4 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                        <?= $left ?> Back
                    </a>
                    <button type="submit"
                        class="w-3/4 bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                        Create deploy key <?= $right ?>
                    </button>
                </div>
            </form>
        <?php elseif ($step === 'giturl_public'): ?>
            <div class="text-gray-800 mb-4">Please enter the public URL (https://github.com/....) below.</div>
            <form action="" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="clone" />
                <?= csrf_field() ?>
                <div>
                    <label for="url" class="block text-sm font-medium text-gray-700">URL to your GitHub Repository</label>
                    <input type="text" id="url" name="url" required
                        value="<?= htmlspecialchars(str_replace('git@github.com:', 'https://github.com/', $_SESSION['URL'] ?? 'https://github.com/'), ENT_QUOTES, 'UTF-8') ?>"
                        class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200" />
                </div>
                <div>
                    <label for="branch" class="block text-sm font-medium text-gray-700">Branch which contains latest
                        released version</label>
                    <input type="text" id="branch" name="branch" required
                        value="<?= htmlspecialchars((string) ($_SESSION['BRANCH'] ?? 'main'), ENT_QUOTES, 'UTF-8') ?>"
                        class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200" />
                </div>
                <div class="flex gap-2">
                    <a href="<?= steplink('selectrepo') ?>"
                        class="w-1/4 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                        <?= $left ?> Back
                    </a>
                    <button type="submit"
                        class="w-3/4 bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                        Checkout <?= $right ?>
                    </button>
                </div>
            </form>
        <?php elseif ($step === 'giturl_private'): ?>
            <div class="text-gray-800 mb-4">Please add the SSH Key to your GitHub repository.</div>
            <div class="font-mono text-green-800 mb-4 break-all">
                <?= nl2br(htmlspecialchars((string) $key, ENT_QUOTES, 'UTF-8')) ?>
            </div>
            <?php if ($sshHostKeyWarning): ?>
                <div class="text-red-700 mb-4">No verified GitHub host key was found. Add GitHub's published SSH host key to the
                    server's ~/.ssh/known_hosts before proceeding. The installer will not trust a key obtained without
                    verification.</div>
            <?php endif; ?>
            <div class="text-gray-800 mb-4">Then enter the SSH URL (git@github.com:....) below.</div>
            <form action="" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="clone" />
                <?= csrf_field() ?>
                <div>
                    <label for="url" class="block text-sm font-medium text-gray-700">URL to your GitHub Repository</label>
                    <input type="text" id="url" name="url" required
                        value="<?= htmlspecialchars(str_replace('https://github.com/', 'git@github.com:', $_SESSION['URL'] ?? 'git@github.com:'), ENT_QUOTES, 'UTF-8') ?>"
                        class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200" />
                </div>
                <div>
                    <label for="branch" class="block text-sm font-medium text-gray-700">Branch which contains latest
                        released version</label>
                    <input type="text" id="branch" name="branch" required
                        value="<?= htmlspecialchars((string) ($_SESSION['BRANCH'] ?? 'main'), ENT_QUOTES, 'UTF-8') ?>"
                        class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200" />
                </div>
                <div class="flex gap-2">
                    <a href="<?= steplink($nohome ? 'selectrepo' : 'home') ?>"
                        class="w-1/4 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                        <?= $left ?> Back
                    </a>
                    <button type="submit"
                        class="w-3/4 bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                        Checkout <?= $right ?>
                    </button>
                </div>
            </form>
        <?php elseif ($step === 'env'): ?>
            <div class="text-gray-800 mb-4">Please check your .env file.</div>
            <?php if (can_move_installer_to_public()): ?>
                <div class="border border-blue-300 bg-blue-50 p-4 mb-4 rounded">
                    <div class="text-gray-800 mb-2">A Laravel public directory was detected. You can move install.php and its
                        authentication file there now. The installer will keep the app URL at the project path and create the
                        Apache rewrite helper during installation.</div>
                    <form action="" method="POST">
                        <?= csrf_field() ?>
                        <button type="submit" name="action" value="move_installer_to_public"
                            class="bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                            Move installer to public directory
                        </button>
                    </form>
                    <div class="text-sm text-gray-600 mt-2">You can also continue without moving it.</div>
                </div>
            <?php endif; ?>
            <?php if ($envExists): ?>
                <div class="text-yellow-800 mb-4">The existing .env contains secrets. Confirm before displaying it. APP_KEY is
                    masked and will be preserved unchanged.</div>
            <?php else: ?>
                <div class="text-gray-800 mb-4">You can leave your APP_KEY empty.</div>
            <?php endif; ?>
            <?php if ($envExists && !$envEditConfirmed): ?>
                <form action="" method="POST" class="space-y-4">
                    <?= csrf_field() ?>
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <a href="<?= steplink(str_starts_with($_SESSION['URL'], 'git@github.com:') ? 'giturl_private' : 'giturl_public') ?>"
                            class="sm:w-1/5 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                            <?= $left ?> Back
                        </a>
                        <button type="submit" name="action" value="show_env"
                            class="sm:w-2/5 bg-amber-600 text-white font-semibold py-2 px-4 rounded hover:bg-amber-800 transition duration-200">
                            Confirm and display .env
                        </button>
                        <button type="submit" name="action" value="skip_env"
                            class="sm:w-2/5 bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                            Skip .env editing
                            <?= $right ?>
                        </button>
                    </div>
                </form>
            <?php else: ?>
                <form action="" method="POST" class="space-y-4">
                    <input type="hidden" name="action" value="setenv" />
                    <?= csrf_field() ?>
                    <div>
                        <label for="env" class="block text-sm font-medium text-gray-700">.env file</label>
                        <textarea id="env" name="env" rows="20"
                            class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200"><?= htmlspecialchars((string) $env, ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>
                    <div class="flex gap-2">
                        <a href="<?= steplink(str_starts_with($_SESSION['URL'], 'git@github.com:') ? 'giturl_private' : 'giturl_public') ?>"
                            class="w-1/4 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                            <?= $left ?> Back
                        </a>
                        <button type="submit"
                            class="w-3/4 bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                            Save .env file and install dependencies<?= $right ?>
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        <?php elseif ($step === 'webhook'): ?>
            <div class="text-gray-800 mb-4">All preparations are done. Please add a webhook on your repository:</div>
            <?php if ($dirs['nginx_config_needed']): ?>
                <div class="border border-yellow-300 bg-yellow-50 p-4 mb-4 rounded text-yellow-900">
                    <div class="font-semibold mb-2">Nginx was detected. No .htaccess file will be created because Nginx does not
                        read it.</div>
                    <div class="mb-2">Example for the detected paths. Add it inside the existing <code>server</code> block.
                        Replace the PHP-FPM endpoint with the one used by your server, and place the PHP-deny rule before any
                        general PHP handler.</div>
                    <pre
                        class="overflow-x-auto whitespace-pre bg-gray-900 text-gray-100 p-4 rounded text-sm"><code><?= htmlspecialchars(nginx_config_example($dirs), ENT_QUOTES, 'UTF-8') ?></code></pre>
                    <div class="mt-2">The installer cannot edit or reload Nginx. Validate the configuration with
                        <code>nginx -t</code> and reload Nginx after adding it.</div>
                </div>
            <?php endif; ?>
            <ul class="list-disc list-inside mb-4 text-gray-800">
                <li>Go to your repo settings: Settings → Webhooks → Add webhook</li>
                <li>Payload URL: <?= htmlspecialchars($dirs['full_deploy_url'], ENT_QUOTES, 'UTF-8') ?></li>
                <li>Content type: application/json</li>
                <?php if (is_secure_request()): ?>
                    <li>Secret: <span class="font-mono"><?= htmlspecialchars((string) $token, ENT_QUOTES, 'UTF-8') ?></span>
                    </li>
                <?php else: ?>
                    <li>Configure HTTPS before viewing the webhook secret.</li>
                <?php endif; ?>
                <li>Events: Just the push event</li>
            </ul>
            <div class="text-gray-800 mb-4">GitHub's initial ping is validated and acknowledged without triggering a deploy.</div>
            <div class="text-gray-800 mb-4">In case you cannot use a webhook, you can directly call the payload URL and run
                it manually.</div>
            <div class="text-green-800 font-bold mb-4">Save the secret if you want to do a manual deploy. You cannot view it
                later anymore.</div>
            <div class="text-gray-800 mb-4">Press the install button now to finish installation.</div>
            <?php if (!empty($_SESSION['EXISTING_HTACCESS_PRESERVED'])): ?>
                <div class="text-yellow-800 mb-4">An existing .htaccess file was preserved. Verify its routing and
                    access-control rules manually before exposing the application.</div>
            <?php endif; ?>
            <form action="" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="install" />
                <?= csrf_field() ?>
                <div class="flex gap-2">
                    <a href="<?= steplink('env') ?>"
                        class="w-1/4 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                        <?= $left ?> Back
                    </a>
                    <button type="submit"
                        class="w-3/4 bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                        Finish installation <?= $right ?>
                    </button>
                </div>
            </form>
        <?php elseif ($step === 'webhook_only'): ?>
            <div class="text-gray-800 mb-4">Deploy file generated. Please add a webhook on your repository:</div>
            <ul class="list-disc list-inside mb-4 text-gray-800">
                <li>Go to your repo settings: Settings → Webhooks → Add webhook</li>
                <li>Payload URL: <?= htmlspecialchars($dirs['full_deploy_url'], ENT_QUOTES, 'UTF-8') ?></li>
                <li>Content type: application/json</li>
                <?php if (is_secure_request()): ?>
                    <li>Secret: <span class="font-mono"><?= htmlspecialchars((string) $token, ENT_QUOTES, 'UTF-8') ?></span>
                    </li>
                <?php else: ?>
                    <li>Configure HTTPS before viewing the webhook secret.</li>
                <?php endif; ?>
                <li>Events: Just the push event</li>
            </ul>
            <div class="text-gray-800 mb-4">GitHub's initial ping is validated and acknowledged without triggering a deploy.</div>
            <div class="text-gray-800 mb-4">In case you cannot use a webhook, you can directly call the payload URL and run
                it manually.</div>
            <div class="text-green-800 font-bold mb-4">Save the secret if you want to do a manual deploy. You cannot view it
                later anymore.</div>
            <div class="text-gray-800 mb-4">Installation done. For security, delete install.php and .installer-auth.php when
                you no longer need the installer. You can keep them for now and make this choice later.</div>
            <form action="" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="deleteinstall" />
                <?= csrf_field() ?>
                <div class="flex flex-col gap-2 sm:flex-row">
                    <a href="<?= htmlspecialchars($dirs['full_webroot'], ENT_QUOTES, 'UTF-8') ?>"
                        class="sm:w-1/2 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                        Keep installer and return to website
                    </a>
                    <button type="submit"
                        class="sm:w-1/2 bg-red-600 text-white font-semibold py-2 px-4 rounded hover:bg-red-800 transition duration-200">
                        Delete installer files
                    </button>
                </div>
            </form>
        <?php elseif ($step === 'done'): ?>
            <div class="text-gray-800 mb-4">Installation done. For security, delete install.php and .installer-auth.php when
                you no longer need the installer. You can keep them for now and make this choice later.</div>
            <?php if ($dirs['nginx_config_needed']): ?>
                <div class="border border-yellow-300 bg-yellow-50 p-4 mb-4 rounded text-yellow-900">
                    <div class="font-semibold mb-2">Nginx was detected. No .htaccess file was created because Nginx does not
                        read it.</div>
                    <div class="mb-2">Example for the detected paths. Add it inside the existing <code>server</code> block.
                        Replace the PHP-FPM endpoint with the one used by your server, and place the PHP-deny rule before any
                        general PHP handler.</div>
                    <pre
                        class="overflow-x-auto whitespace-pre bg-gray-900 text-gray-100 p-4 rounded text-sm"><code><?= htmlspecialchars(nginx_config_example($dirs), ENT_QUOTES, 'UTF-8') ?></code></pre>
                    <div class="mt-2">The installer cannot edit or reload Nginx. Validate the configuration with
                        <code>nginx -t</code> and reload Nginx after adding it.</div>
                </div>
            <?php endif; ?>
            <form action="" method="POST" class="space-y-4">
                <input type="hidden" name="action" value="deleteinstall" />
                <?= csrf_field() ?>
                <div class="flex flex-col gap-2 sm:flex-row">
                    <a href="<?= htmlspecialchars($dirs['full_webroot'], ENT_QUOTES, 'UTF-8') ?>"
                        class="sm:w-1/2 bg-gray-600 text-white text-center font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                        Keep installer and return to website
                    </a>
                    <button type="submit"
                        class="sm:w-1/2 bg-red-600 text-white font-semibold py-2 px-4 rounded hover:bg-red-800 transition duration-200">
                        Delete installer files
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>
    <div class="absolute right-0 top-0 m-2 text-gray-400">v<?= VERSION ?></div>

</body>

</html>

<?php
function deployfile($token)
{
    global $base_dir, $dirs, $public_dir;
    global $home;
    $repository = $_SESSION['URL'] ?? '';
    $branch = $_SESSION['BRANCH'] ?? '';
    if ($repository === '') {
        $remote = run_command(['git', 'remote', 'get-url', 'origin'], $base_dir);
        $repository = $remote['code'] === 0 ? ($remote['output'][0] ?? '') : '';
    }
    if ($branch === '') {
        $currentBranch = run_command(['git', 'branch', '--show-current'], $base_dir);
        $branch = $currentBranch['code'] === 0 ? ($currentBranch['output'][0] ?? '') : '';
    }
    $validRepository = preg_match('/\A(?:https:\/\/github\.com\/[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+(?:\.git)?\/?|git@github\.com:[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+(?:\.git)?)\z/', $repository) === 1;
    $validBranch = preg_match('/\A[A-Za-z0-9._\/-]{1,200}\z/', $branch) === 1 && !str_contains($branch, '..') && !str_starts_with($branch, '-');
    if (!$validRepository || !$validBranch) {
        throw new RuntimeException('A valid GitHub repository and branch must be configured before generating deploy.php.');
    }
    $projectRoot = realpath($base_dir);
    $publicDirectory = realpath($public_dir);
    if (
        $projectRoot === false || $publicDirectory === false
        || $publicDirectory !== $projectRoot && !str_starts_with($publicDirectory, $projectRoot . DIRECTORY_SEPARATOR)
    ) {
        throw new RuntimeException('The installer authentication file must be inside the project root.');
    }
    $publicPrefix = $publicDirectory === $projectRoot
        ? ''
        : trim(str_replace(DIRECTORY_SEPARATOR, '/', substr($publicDirectory, strlen($projectRoot))), '/');
    $publicPathPrefix = $publicPrefix === '' ? '' : $publicPrefix . '/';
    $config = base64_encode(json_encode([
        'repository' => $repository,
        'branch' => $branch,
        'project_root' => $base_dir,
        'deployment_endpoint_path' => $publicPathPrefix . 'deploy.php',
        'installer_path' => $publicPathPrefix . 'install.php',
        'installer_auth_path' => $publicPathPrefix . '.installer-auth.php',
        'php' => get_php_executable(),
        'composer' => get_composer_executable(),
        'home' => $home,
        'health_url' => rtrim($dirs['full_webroot'], '/') . '/up',
    ], JSON_THROW_ON_ERROR));
    $deployfile = <<<'EOD'
    <?php

    define('DEPLOYSECRET', '####TOKEN####');
    define('DEPLOYCONFIG', json_decode(base64_decode('####CONFIG####', true), true, 512, JSON_THROW_ON_ERROR));

    function deployment_headers(): array
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (str_starts_with($name, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value;
            }
        }
        return $headers;
    }

    function expected_repository(): string
    {
        $repository = DEPLOYCONFIG['repository'];
        if (preg_match('/(?:github\.com[:\/])([^\/]+\/[^\/]+?)(?:\.git)?\/?$/', $repository, $matches) !== 1) {
            return '';
        }
        return strtolower($matches[1]);
    }

    function github_payload(): ?array
    {
        $headers = deployment_headers();
        if (!isset($headers['x-hub-signature-256']) && !isset($headers['x-github-event'])) {
            return null;
        }
        if (!isset($headers['x-hub-signature-256'], $headers['x-github-event'])
            || $_SERVER['REQUEST_METHOD'] !== 'POST'
            || !in_array($headers['x-github-event'], ['push', 'ping'], true)) {
            http_response_code(403);
            exit('Unsupported webhook request.');
        }

        $body = file_get_contents('php://input');
        if ($body === false || strlen($body) > 1048576) {
            http_response_code(413);
            exit('Invalid webhook payload.');
        }
        $signature = 'sha256=' . hash_hmac('sha256', $body, DEPLOYSECRET);
        if (!hash_equals($signature, $headers['x-hub-signature-256'])) {
            http_response_code(403);
            exit('Invalid webhook signature.');
        }

        try {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            http_response_code(400);
            exit('Invalid webhook JSON.');
        }
        $repository = strtolower((string) ($payload['repository']['full_name'] ?? ''));
        if ($repository === '' || !hash_equals(expected_repository(), $repository)) {
            http_response_code(400);
            exit('Webhook repository is invalid.');
        }
        if ($headers['x-github-event'] === 'ping') {
            http_response_code(200);
            exit('Webhook ping received.');
        }

        $expectedRef = 'refs/heads/' . DEPLOYCONFIG['branch'];
        if (($payload['ref'] ?? null) !== $expectedRef
            || preg_match('/\A[0-9a-f]{40,64}\z/i', (string) ($payload['after'] ?? '')) !== 1) {
            http_response_code(400);
            exit('Webhook repository, branch, or commit is invalid.');
        }

        $payload['_delivery'] = (string) ($headers['x-github-delivery'] ?? '');
        if (preg_match('/\A[0-9a-f-]{36}\z/i', $payload['_delivery']) !== 1) {
            http_response_code(400);
            exit('Webhook delivery identifier is invalid.');
        }
        return $payload;
    }

    function safe_diagnostic(string $line): string
    {
        $line = preg_replace('/(https?:\/\/)[^\/@\s]+:[^\/@\s]+@/i', '$1[redacted]@', $line);
        $line = preg_replace('/(-----BEGIN [^-]*PRIVATE KEY-----).*?(-----END [^-]*PRIVATE KEY-----)/s', '$1[redacted]$2', (string) $line);
        return substr((string) $line, 0, 1000);
    }

    function command(array $arguments, string $directory, ?array $environment = null): array
    {
        if (!function_exists('proc_open')) {
            return ['code' => 127, 'output' => ['PHP proc_open is disabled.']];
        }
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]];
        $currentEnvironment = getenv();
        $env = is_array($currentEnvironment) ? $currentEnvironment : [];
        if ($environment !== null) {
            $env = array_replace($env, $environment);
        }
        if (PHP_OS_FAMILY !== 'Windows' && ($env['PATH'] ?? '') === '') {
            $env['PATH'] = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
        }
        if (PHP_OS_FAMILY !== 'Windows' && isset($arguments[0]) && $arguments[0] !== ''
            && !str_contains($arguments[0], DIRECTORY_SEPARATOR)) {
            foreach (explode(PATH_SEPARATOR, $env['PATH'] ?? '') as $pathDirectory) {
                if ($pathDirectory === '') {
                    continue;
                }
                $candidate = $pathDirectory . DIRECTORY_SEPARATOR . $arguments[0];
                if (is_file($candidate) && is_executable($candidate)) {
                    $arguments[0] = $candidate;
                    break;
                }
            }
        }
        $process = proc_open($arguments, $descriptors, $pipes, $directory, $env, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            return ['code' => 127, 'output' => ['Could not start command.']];
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        $lines = preg_split('/\r\n|\r|\n/', trim((string) $output), -1, PREG_SPLIT_NO_EMPTY);
        return ['code' => $code, 'output' => array_map('safe_diagnostic', array_slice($lines, -100))];
    }

    function deployment_composer_command(array $arguments): array
    {
        if (PHP_OS_FAMILY !== 'Windows' && DEPLOYCONFIG['composer'] !== 'composer') {
            return array_merge([DEPLOYCONFIG['php'], DEPLOYCONFIG['composer']], $arguments);
        }

        return array_merge([DEPLOYCONFIG['composer']], $arguments);
    }

    function git_environment(): ?array
    {
        if (!str_starts_with(DEPLOYCONFIG['repository'], 'git@github.com:')) {
            return null;
        }
        $home = DEPLOYCONFIG['home'];
        $sshDirectory = realpath($home . '/.ssh');
        $privateKey = realpath($home . '/.ssh/deploy-git');
        $knownHosts = realpath($home . '/.ssh/known_hosts');
        $keyPermissions = $privateKey === false ? false : fileperms($privateKey);
        if ($sshDirectory === false || $privateKey === false || $knownHosts === false
            || !is_file($privateKey) || !is_file($knownHosts)
            || is_link($home . '/.ssh') || is_link($home . '/.ssh/deploy-git') || is_link($home . '/.ssh/known_hosts')
            || !str_starts_with($privateKey, $sshDirectory . DIRECTORY_SEPARATOR)
            || !str_starts_with($knownHosts, $sshDirectory . DIRECTORY_SEPARATOR)
            || $keyPermissions === false || ($keyPermissions & 0077) !== 0) {
            throw new RuntimeException('Private repository SSH configuration is incomplete.');
        }
        $hostKey = command(['ssh-keygen', '-F', 'github.com'], $home);
        if ($hostKey['code'] !== 0) {
            throw new RuntimeException('The verified GitHub host key is missing.');
        }

        return [
            'GIT_SSH_COMMAND' => 'ssh -i ' . escapeshellarg($privateKey)
                . ' -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=' . escapeshellarg($knownHosts),
        ];
    }

    function save_history(array $record): void
    {
        $path = DEPLOYCONFIG['project_root'] . '/.deploy-history.jsonl';
        if (is_link($path) || (file_exists($path) && !is_file($path))
            || (file_exists($path) && (stat($path)['nlink'] ?? 0) > 1)) {
            throw new RuntimeException('Deployment history path must be a regular, unlinked file.');
        }
        if (file_exists($path) && !chmod($path, 0600)) {
            throw new RuntimeException('Unable to secure deployment history permissions.');
        }
        $previousUmask = umask(0077);
        try {
            $written = file_put_contents($path, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL, FILE_APPEND | LOCK_EX);
        } finally {
            umask($previousUmask);
        }
        if ($written === false || !chmod($path, 0600)) {
            throw new RuntimeException('Unable to write deployment history.');
        }
    }

    function clear_stale_deployment_lock(): array
    {
        $path = DEPLOYCONFIG['project_root'] . '/.deploy.lock';
        if (is_link($path)) {
            return ['ok' => false, 'message' => 'The deployment lock is a symbolic link; it was not removed.'];
        }
        if (!file_exists($path)) {
            return ['ok' => true, 'message' => 'No deployment lock exists.'];
        }
        $initialStat = @stat($path);
        if (!is_file($path) || $initialStat === false || ($initialStat['nlink'] ?? 0) !== 1) {
            return ['ok' => false, 'message' => 'The deployment lock is not a regular, unlinked file; it was not removed.'];
        }

        $contents = @file_get_contents($path);
        $owner = $contents === false ? null : json_decode($contents, true);
        $ownerPid = is_array($owner) ? ($owner['pid'] ?? null) : null;
        if (!is_array($owner) || !is_int($ownerPid) || $ownerPid < 1) {
            return ['ok' => false, 'message' => 'The lock owner cannot be verified; it was not removed.'];
        }
        if (!isset($owner['lock_version'])) {
            $legacyHandle = @fopen($path, 'r+');
            $legacyStat = is_resource($legacyHandle) ? fstat($legacyHandle) : false;
            $sameFile = $legacyStat !== false && $initialStat !== false
                && $legacyStat['dev'] === $initialStat['dev']
                && $legacyStat['ino'] === $initialStat['ino'];
            $legacyLocked = $sameFile && flock($legacyHandle, LOCK_EX | LOCK_NB);
            if (!$legacyLocked) {
                if (is_resource($legacyHandle)) {
                    fclose($legacyHandle);
                }
                return ['ok' => false, 'message' => 'The legacy lock is active or cannot be verified; it was not removed.'];
            }
            $currentContents = @file_get_contents($path);
            clearstatcache(true, $path);
            $currentStat = @stat($path);
            if ($currentStat === false || $currentStat['dev'] !== $initialStat['dev']
                || $currentStat['ino'] !== $initialStat['ino'] || $currentContents !== $contents) {
                flock($legacyHandle, LOCK_UN);
                fclose($legacyHandle);
                return ['ok' => false, 'message' => 'The deployment lock changed while being checked; it was not removed.'];
            }
            $removed = unlink($path);
            flock($legacyHandle, LOCK_UN);
            fclose($legacyHandle);
            return $removed
                ? ['ok' => true, 'message' => 'The stale deployment lock was removed.']
                : ['ok' => false, 'message' => 'Unable to remove the stale deployment lock.'];
        }
        if ($owner['lock_version'] !== 2
            || !is_string($owner['host'] ?? null)
            || !is_string($owner['boot_id'] ?? null)
            || !is_string($owner['pid_namespace'] ?? null)) {
            return ['ok' => false, 'message' => 'The lock owner cannot be verified in this runtime; it was not removed.'];
        }
        $host = gethostname();
        $bootIdPath = '/proc/sys/kernel/random/boot_id';
        $bootId = is_file($bootIdPath) ? trim((string) @file_get_contents($bootIdPath)) : '';
        $pidNamespace = @readlink('/proc/self/ns/pid');
        if (!is_string($host) || $host === ''
            || !is_string($owner['host'] ?? null) || !hash_equals($host, $owner['host'])
            || $bootId === '' || !is_string($owner['boot_id'] ?? null) || !hash_equals($bootId, $owner['boot_id'])
            || !is_string($pidNamespace) || $pidNamespace === ''
            || !is_string($owner['pid_namespace'] ?? null) || !hash_equals($pidNamespace, $owner['pid_namespace'])) {
            return ['ok' => false, 'message' => 'The lock owner cannot be verified in this runtime; it was not removed.'];
        }
        if (is_dir('/proc/' . $ownerPid)) {
            return ['ok' => false, 'message' => 'The lock owner process is still running; the lock was not removed.'];
        }

        clearstatcache(true, $path);
        $currentStat = @stat($path);
        $currentContents = @file_get_contents($path);
        if ($initialStat === false || $currentStat === false
            || $initialStat['dev'] !== $currentStat['dev'] || $initialStat['ino'] !== $currentStat['ino']
            || $contents === false || $currentContents !== $contents) {
            return ['ok' => false, 'message' => 'The deployment lock changed while being checked; it was not removed.'];
        }
        if (!unlink($path)) {
            return ['ok' => false, 'message' => 'Unable to remove the stale deployment lock.'];
        }
        return ['ok' => true, 'message' => 'The stale deployment lock was removed.'];
    }

    function successful_delivery_exists(string $delivery): bool
    {
        $path = DEPLOYCONFIG['project_root'] . '/.deploy-history.jsonl';
        if (is_link($path) || !is_file($path)) {
            return false;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines ?: [] as $line) {
            $record = json_decode($line, true);
            if (($record['delivery'] ?? null) === $delivery && ($record['status'] ?? null) === 'succeeded') {
                return true;
            }
        }
        return false;
    }

    function sensitive_tracked_paths(array $paths): array
    {
        return array_values(array_filter($paths, static function (string $path): bool {
            if ($path === '.env' || (str_starts_with($path, '.env.') && $path !== '.env.example')) {
                return true;
            }
            foreach (['storage/', 'bootstrap/cache/'] as $directory) {
                if (str_starts_with($path, $directory) && basename($path) !== '.gitignore') {
                    return true;
                }
            }
            return false;
        }));
    }

    function health_check(): array
    {
        $context = stream_context_create(['http' => ['timeout' => 10, 'follow_location' => 0, 'ignore_errors' => true]]);
        $response = @fopen(DEPLOYCONFIG['health_url'], 'rb', false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+([0-9]{3})/', $header, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }
        $responded = is_resource($response);
        if (is_resource($response)) {
            fclose($response);
        }
        return ['ok' => $responded && $status >= 200 && $status < 300, 'status' => $status];
    }

    function restore_previous_commit(string $root, string $commit): array
    {
        $checkout = command(['git', 'checkout', '--detach', '--force', $commit], $root);
        $dependencies = $checkout['code'] === 0
            ? command(deployment_composer_command(['install', '--no-dev', '--optimize-autoloader']), $root, DEPLOYCONFIG['home'] === '' ? null : ['HOME' => DEPLOYCONFIG['home']])
            : ['code' => 1, 'output' => []];
        $optimized = $checkout['code'] === 0 && $dependencies['code'] === 0
            ? command([DEPLOYCONFIG['php'], 'artisan', 'optimize'], $root)
            : ['code' => 1, 'output' => []];
        $health = $checkout['code'] === 0 && $dependencies['code'] === 0 && $optimized['code'] === 0
            ? health_check()
            : ['ok' => false, 'status' => 0];

        return [
            'attempted' => true,
            'commit' => $commit,
            'ok' => $checkout['code'] === 0 && $dependencies['code'] === 0 && $optimized['code'] === 0 && $health['ok'],
            'health_check' => $health,
            'output' => array_merge($checkout['output'], $dependencies['output'], $optimized['output']),
        ];
    }

    function deploy(string $mode, ?array $payload = null): array
    {
        set_time_limit(600);
        $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
        $root = DEPLOYCONFIG['project_root'];
        $record = [
            'id' => $id,
            'timestamp' => gmdate(DATE_ATOM),
            'repository' => DEPLOYCONFIG['repository'],
            'branch' => DEPLOYCONFIG['branch'],
            'mode' => 'direct',
            'trigger' => $mode,
            'delivery' => $payload['_delivery'] ?? null,
            'status' => 'running',
            'commit' => null,
            'stages' => [],
            'health_check' => null,
            'rollback' => null,
        ];
        $lockPath = $root . '/.deploy.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))
            || (file_exists($lockPath) && (stat($lockPath)['nlink'] ?? 0) > 1)) {
            return ['ok' => false, 'message' => 'The deployment lock path is not a safe regular file; refusing to continue.'];
        }
        $recordBlocked = static function (string $message) use (&$record, $id): array {
            $record['status'] = 'blocked';
            $record['error'] = $message;
            try {
                save_history($record);
            } catch (Throwable $exception) {
                return ['ok' => false, 'message' => $message . ' Its history could not be recorded: ' . safe_diagnostic($exception->getMessage()), 'id' => $id];
            }
            return ['ok' => false, 'message' => $message, 'id' => $id];
        };
        $existingLockMessage = 'The deployment lock already exists. Another deployment may be running, or a previous run may have stopped before cleanup; verify before removing the lock.';
        if (file_exists($lockPath)) {
            return $recordBlocked($existingLockMessage);
        }
        $previousUmask = umask(0077);
        try {
            $lock = @fopen($lockPath, 'x');
        } finally {
            umask($previousUmask);
        }
        if ($lock === false) {
            return file_exists($lockPath)
                ? $recordBlocked($existingLockMessage)
                : ['ok' => false, 'message' => 'Unable to create the deployment lock file.', 'id' => $id];
        }
        $lockData = json_encode([
            'lock_version' => 2,
            'id' => $id,
            'pid' => getmypid(),
            'host' => gethostname(),
            'boot_id' => is_file('/proc/sys/kernel/random/boot_id')
                ? trim((string) @file_get_contents('/proc/sys/kernel/random/boot_id'))
                : null,
            'pid_namespace' => @readlink('/proc/self/ns/pid') ?: null,
            'started_at' => $record['timestamp'],
        ], JSON_THROW_ON_ERROR);
        $lockWritten = chmod($lockPath, 0600)
            && fwrite($lock, $lockData) === strlen($lockData)
            && fflush($lock);
        if (!$lockWritten) {
            fclose($lock);
            if (is_file($lockPath) && !is_link($lockPath) && (stat($lockPath)['nlink'] ?? 0) === 1) {
                if (!unlink($lockPath)) {
                    error_log('Unable to remove the deployment lock after writing its owner data failed.');
                }
            }
            return ['ok' => false, 'message' => 'Unable to write secure deployment lock data.', 'id' => $id];
        }
        $releaseLock = static function () use ($lockPath, $id): bool {
            if (is_link($lockPath) || !is_file($lockPath) || (stat($lockPath)['nlink'] ?? 0) !== 1) {
                return false;
            }
            $contents = file_get_contents($lockPath);
            $owner = $contents === false ? null : json_decode($contents, true);
            if (!is_array($owner) || !is_string($owner['id'] ?? null) || !hash_equals($id, $owner['id'])) {
                return false;
            }
            return unlink($lockPath);
        };

        $previousCommit = null;
        $checkoutStarted = false;
        $failure = null;
        $runStage = static function (string $name, array $arguments, ?array $environment = null) use (&$record, $root): bool {
            $result = command($arguments, $root, $environment);
            $record['stages'][] = ['name' => $name, 'status' => $result['code'] === 0 ? 'completed' : 'failed', 'exit_code' => $result['code'], 'output' => $result['output']];
            if ($result['code'] !== 0) {
                $record['status'] = 'failed';
                $record['error'] = $name . ' failed.';
                return false;
            }
            return true;
        };

        try {
            $reservedPaths = [
                '.deploy.lock',
                '.deploy-history.jsonl',
                DEPLOYCONFIG['deployment_endpoint_path'],
                DEPLOYCONFIG['installer_path'],
                DEPLOYCONFIG['installer_auth_path'],
            ];
            foreach ($reservedPaths as $reservedPath) {
                if (is_link($root . '/' . $reservedPath)
                    || (file_exists($root . '/' . $reservedPath) && !is_file($root . '/' . $reservedPath))) {
                    $failure = 'A reserved deployment state path is a symbolic link.';
                    break;
                }
                $tracked = command(['git', 'ls-files', '--error-unmatch', '--', ':(literal)' . $reservedPath], $root);
                if ($tracked['code'] === 0) {
                    $failure = 'A repository file conflicts with reserved deployment state: ' . $reservedPath;
                    break;
                }
            }
            if ($failure !== null) {
                $record['status'] = 'failed';
                $record['error'] = $failure;
                save_history($record);
                return ['ok' => false, 'message' => $failure, 'id' => $id];
            }
            $reservedPathExclusions = array_map(
                static fn (string $path): string => ':(exclude,literal)' . $path,
                $reservedPaths
            );
            $workingTree = command([
                'git', 'status', '--porcelain', '--untracked-files=all', '--',
                '.',
                ...$reservedPathExclusions,
            ], $root);
            if ($workingTree['code'] !== 0 || $workingTree['output'] !== []) {
                $record['stages'][] = ['name' => 'working-tree-validation', 'status' => 'failed', 'output' => $workingTree['output']];
                $record['status'] = 'failed';
                $record['error'] = 'The repository working tree is not clean; refusing to overwrite local changes.';
                $failure = $record['error'];
            } else {
                $record['stages'][] = ['name' => 'working-tree-validation', 'status' => 'completed'];
                if (!is_file($root . '/composer.json') || is_link($root . '/composer.json')
                    || !is_file($root . '/composer.lock') || is_link($root . '/composer.lock')
                    || !is_file($root . '/artisan') || is_link($root . '/artisan')) {
                    $record['stages'][] = ['name' => 'project-manifest-validation', 'status' => 'failed'];
                    $failure = 'Regular composer.json, composer.lock, and artisan files are required.';
                    $record['status'] = 'failed';
                    $record['error'] = $failure;
                } else {
                    $record['stages'][] = ['name' => 'project-manifest-validation', 'status' => 'completed'];
                }
                $remote = command(['git', 'remote', 'get-url', 'origin'], $root);
                $configuredRemote = $remote['code'] === 0 ? trim(implode('', $remote['output'])) : '';
                if ($failure === null && $configuredRemote !== DEPLOYCONFIG['repository']) {
                    $record['stages'][] = ['name' => 'repository-validation', 'status' => 'failed'];
                    $failure = 'The repository remote does not match the installer configuration.';
                    $record['status'] = 'failed';
                    $record['error'] = $failure;
                } elseif ($failure === null) {
                    $record['stages'][] = ['name' => 'repository-validation', 'status' => 'completed'];
                }
                if ($failure !== null) {
                    save_history($record);
                    return ['ok' => false, 'message' => $failure, 'id' => $id];
                }
                $trackedSensitivePaths = command(['git', 'ls-files', '--', '.env', '.env.*', 'storage', 'bootstrap/cache'], $root);
                if ($trackedSensitivePaths['code'] !== 0 || sensitive_tracked_paths($trackedSensitivePaths['output']) !== []) {
                    $failure = 'Environment, persistent storage, and generated cache files must not be tracked by Git.';
                    $record['stages'][] = ['name' => 'persistent-file-validation', 'status' => 'failed'];
                    $record['status'] = 'failed';
                    $record['error'] = $failure;
                    save_history($record);
                    return ['ok' => false, 'message' => $failure, 'id' => $id];
                }
                $record['stages'][] = ['name' => 'persistent-file-validation', 'status' => 'completed'];
                $previous = command(['git', 'rev-parse', 'HEAD'], $root);
                $previousCommit = $previous['code'] === 0 ? trim(implode('', $previous['output'])) : null;
                if (!$runStage('git-fetch', ['git', 'fetch', '--no-tags', 'origin', 'refs/heads/' . DEPLOYCONFIG['branch']], git_environment())) {
                    $failure = 'Git fetch failed.';
                } else {
                    $resolved = command(['git', 'rev-parse', 'FETCH_HEAD'], $root);
                    $commit = $resolved['code'] === 0 ? trim(implode('', $resolved['output'])) : '';
                    $expected = $payload['after'] ?? null;
                    if (preg_match('/\A[0-9a-f]{40,64}\z/i', $commit) !== 1 || ($expected !== null && !hash_equals(strtolower($commit), strtolower($expected)))) {
                        $record['status'] = 'failed';
                        $failure = 'Fetched commit did not match the requested deployment commit.';
                    } else {
                        $candidateStatePathSpecs = array_map(static fn (string $path): string => ':(literal)' . $path, $reservedPaths);
                        $candidateStateFiles = command(['git', 'ls-tree', '-r', '--name-only', $commit, '--', ...$candidateStatePathSpecs], $root);
                        if ($candidateStateFiles['code'] !== 0 || $candidateStateFiles['output'] !== []) {
                            $record['stages'][] = ['name' => 'deployment-path-validation', 'status' => 'failed'];
                            $failure = 'The selected commit contains a file reserved for deployment state.';
                        } else {
                            $record['stages'][] = ['name' => 'deployment-path-validation', 'status' => 'completed'];
                            $candidateSensitivePaths = command(['git', 'ls-tree', '-r', '--name-only', $commit, '--', '.env', '.env.*', 'storage', 'bootstrap/cache'], $root);
                            if ($candidateSensitivePaths['code'] !== 0 || sensitive_tracked_paths($candidateSensitivePaths['output']) !== []) {
                                $record['stages'][] = ['name' => 'persistent-file-validation', 'status' => 'failed'];
                                $failure = 'The selected commit tracks environment, persistent storage, or generated cache files.';
                            } else {
                                $record['stages'][] = ['name' => 'persistent-file-validation', 'status' => 'completed'];
                            }
                            if ($failure !== null) {
                                $record['status'] = 'failed';
                            } else {
                        $record['commit'] = $commit;
                        $checkoutStarted = true;
                        if (!$runStage('git-checkout', ['git', 'checkout', '--detach', '--force', $commit])) {
                            $failure = 'Git checkout failed.';
                        } elseif (is_link($root . '/package.json')) {
                            $record['stages'][] = ['name' => 'frontend-detection', 'status' => 'failed'];
                            $failure = 'Refusing to follow a symbolic link at package.json.';
                        } elseif (!$runStage('composer-install', deployment_composer_command(['install', '--no-dev', '--optimize-autoloader']), DEPLOYCONFIG['home'] === '' ? null : ['HOME' => DEPLOYCONFIG['home']])) {
                            $failure = 'Composer installation failed.';
                        } else {
                            $packagePath = $root . '/package.json';
                            $packageContents = is_file($packagePath) ? file_get_contents($packagePath) : null;
                            $packageJson = $packageContents === null ? null : json_decode($packageContents, true);
                            if (file_exists($packagePath) && (!is_file($packagePath) || !is_array($packageJson))) {
                                $record['stages'][] = ['name' => 'frontend-detection', 'status' => 'failed'];
                                $failure = 'package.json is not a valid regular JSON file.';
                            } else {
                                $record['stages'][] = ['name' => 'frontend-detection', 'status' => 'completed'];
                            }
                            if ($failure === null && isset($packageJson['scripts']['build'])) {
                                if (!is_file($root . '/package-lock.json') || is_link($root . '/package-lock.json')) {
                                    $failure = 'package-lock.json is required when a frontend build is configured.';
                                }
                                $installCommand = ['npm', 'ci'];
                                if ($failure === null && !$runStage('frontend-install', $installCommand)) {
                                    $failure = 'Frontend dependency installation failed.';
                                } elseif ($failure === null && !$runStage('frontend-build', ['npm', 'run', 'build'])) {
                                    $failure = 'Frontend build failed.';
                                }
                            }
                            if ($failure === null && !$runStage('database-migrations', [DEPLOYCONFIG['php'], 'artisan', 'migrate', '--force'])) {
                                $failure = 'Database migrations failed.';
                            }
                            if ($failure === null && !$runStage('storage-link', [DEPLOYCONFIG['php'], 'artisan', 'storage:link'])) {
                                $failure = 'Storage link preparation failed.';
                            }
                            if ($failure === null && !$runStage('laravel-optimize', [DEPLOYCONFIG['php'], 'artisan', 'optimize'])) {
                                $failure = 'Laravel optimization failed.';
                            }
                            if ($failure === null) {
                                $record['health_check'] = health_check();
                                $record['stages'][] = ['name' => 'health-check', 'status' => $record['health_check']['ok'] ? 'completed' : 'failed', 'http_status' => $record['health_check']['status']];
                                if (!$record['health_check']['ok']) {
                                    $failure = 'Health check failed.';
                                }
                            }
                                }
                        }
                        }
                    }
                }
            }

            if ($failure !== null) {
                if ($checkoutStarted && $previousCommit !== null && preg_match('/\A[0-9a-f]{40,64}\z/i', $previousCommit) === 1) {
                    $record['rollback'] = restore_previous_commit($root, $previousCommit);
                } else {
                    $record['rollback'] = ['attempted' => false, 'ok' => false, 'message' => 'No previous commit was available.'];
                }
                $record['status'] = 'failed';
                $record['error'] = $failure;
            } else {
                $record['status'] = 'succeeded';
            }
            save_history($record);
            return ['ok' => $record['status'] === 'succeeded', 'message' => $record['status'] === 'succeeded' ? 'Deployment succeeded.' : $failure, 'id' => $id];
        } catch (Throwable $exception) {
            if ($checkoutStarted && $previousCommit !== null && preg_match('/\A[0-9a-f]{40,64}\z/i', $previousCommit) === 1) {
                $record['rollback'] = restore_previous_commit($root, $previousCommit);
            }
            $record['status'] = 'failed';
            $record['error'] = 'Unexpected deployment error: ' . safe_diagnostic($exception->getMessage());
            try {
                save_history($record);
            } catch (Throwable) {
                return ['ok' => false, 'message' => 'Deployment failed and the deployment history could not be written.', 'id' => $id];
            }
            return ['ok' => false, 'message' => 'Deployment failed. See the private deployment history for diagnostics.', 'id' => $id];
        } finally {
            fclose($lock);
            if (!$releaseLock()) {
                error_log('Unable to release deployment lock after deployment completion.');
            }
        }
    }

    if (!defined('RUNDEPLOY')) {
        define('RUNDEPLOY', true);
    }
    if (!RUNDEPLOY) {
        return;
    }

    $payload = github_payload();
    if ($payload !== null) {
        if (successful_delivery_exists($payload['_delivery'])) {
            http_response_code(200);
            exit('This webhook delivery has already been completed.');
        }
        $result = deploy('github-webhook', $payload);
        http_response_code($result['ok'] ? 200 : 503);
        exit($result['ok'] ? 'Deployment completed.' : 'Deployment failed. ' . $result['message']);
    }

    if ((!isset($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') && (string) ($_SERVER['SERVER_PORT'] ?? '') !== '443') {
        http_response_code(400);
        exit('Use HTTPS for manual deployment.');
    }

    if (!isset($_SESSION)) {
        ini_set('session.use_strict_mode', '1');
        session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'samesite' => 'Lax']);
        session_start();
    }
    if (empty($_SESSION['DEPLOY_CSRF'])) {
        $_SESSION['DEPLOY_CSRF'] = bin2hex(random_bytes(32));
    }
    if (($_SESSION['DEPLOY_FAILURES'] ?? 0) >= 5
        && ($_SESSION['DEPLOY_FAILURES_UNTIL'] ?? 0) > time()) {
        http_response_code(429);
        exit('Too many failed authentication attempts. Try again later.');
    }
    $error = '';
    $success = '';
    $action = (string) ($_POST['action'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['deploy', 'clear_lock'], true)) {
        if (!hash_equals($_SESSION['DEPLOY_CSRF'], (string) ($_POST['_csrf'] ?? ''))) {
            http_response_code(403);
            exit('The request could not be verified.');
        }
        if (!hash_equals(DEPLOYSECRET, (string) ($_POST['secret'] ?? ''))) {
            $_SESSION['DEPLOY_FAILURES'] = ($_SESSION['DEPLOY_FAILURES'] ?? 0) + 1;
            $_SESSION['DEPLOY_FAILURES_UNTIL'] = time() + 300;
            http_response_code(403);
            $error = 'Invalid deployment credentials.';
        } else {
            $_SESSION['DEPLOY_FAILURES'] = 0;
            $_SESSION['DEPLOY_FAILURES_UNTIL'] = 0;
            if (!session_write_close()) {
                http_response_code(500);
                exit('Unable to release the deployment session.');
            }
            $result = $action === 'deploy'
                ? deploy('manual')
                : clear_stale_deployment_lock();
            if ($result['ok']) {
                $success = $result['message'] . (isset($result['id']) ? ' Deployment ID: ' . $result['id'] : '');
            } else {
                $error = $result['message'] . (isset($result['id']) ? ' Deployment ID: ' . $result['id'] : '');
            }
        }
    }
    ?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
        <meta charset="UTF-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1.0" />
        <title>Deployment</title>

        <!-- Bunny Fonts: Inter -->
        <link href="https://fonts.bunny.net/css?family=inter:400,600" rel="stylesheet" />

        <!-- Tailwind CSS CDN -->
        <script src="https://cdn.tailwindcss.com"></script>

        <style>
            body {
                font-family: 'Inter', sans-serif;
            }
        </style>
    </head>

    <body class="bg-gray-100 flex items-center justify-center min-h-screen">

        <div class="bg-white p-8 m-8 rounded shadow-md w-4/5">
            <h1 class="text-2xl font-semibold text-gray-800 mb-6">Laravel deployment</h1>
            <?php if ($error): ?>
                <h2 class="text-lg font-semibold text-red-600 mb-6"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></h2>
            <?php endif; ?>
            <?php if ($success): ?>
                <h2 class="text-lg font-semibold text-green-600 mb-6"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></h2>
            <?php endif; ?>
            <div class="text-gray-800 mb-4">Please enter your deployment secret</div>
            <form action="" method="POST" class="space-y-4">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($_SESSION['DEPLOY_CSRF'], ENT_QUOTES, 'UTF-8') ?>" />
                <div>
                    <label for="type" class="block text-sm font-medium text-gray-700">Secret</label>
                    <input type="password" id="secret" name="secret" required
                        class="mt-1 block w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring focus:ring-blue-200" />
                </div>
                <div class="flex gap-2">
                    <button type="submit" name="action" value="deploy"
                        class="w-full bg-blue-600 text-white font-semibold py-2 px-4 rounded hover:bg-blue-800 transition duration-200">
                        Deploy
                    </button>
                    <button type="submit" name="action" value="clear_lock"
                        class="w-full bg-gray-600 text-white font-semibold py-2 px-4 rounded hover:bg-gray-800 transition duration-200">
                        Remove stale lock
                    </button>
                </div>
                <p class="text-sm text-gray-600">The lock can only be removed when its owner process is verifiably no longer running.</p>
            </form>
        </div>
        <div class="absolute right-0 top-0 m-2 text-gray-400">v####VERSION####</div>

    </body>

    </html>
    EOD;
    $deployfile = str_replace('####VERSION####', VERSION, $deployfile);
    $deployfile = str_replace('####TOKEN####', $token ?? generateToken(), $deployfile);
    $deployfile = str_replace('####CONFIG####', $config, $deployfile);
    return $deployfile;
}

function nginx_config_example(array $dirs): string
{
    $appPath = rtrim($dirs['webroot'], '/');
    if ($appPath === '') {
        return "# This app is configured at the domain root. A subdirectory location would replace the existing site's root routing.\n"
            . "# Configure the Nginx server root and Laravel front controller manually for this layout.";
    }

    $quoteConfigValue = static function (string $value): string {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    };
    $indexUri = $appPath . '/index.php';
    $installUri = rtrim(dirname($dirs['url']), '/') . '/install.php';
    if ($installUri === '') {
        $installUri = '/install.php';
    }
    $deployUri = parse_url($dirs['full_deploy_url'], PHP_URL_PATH) ?: '/deploy.php';
    $phpRoutes = [];
    $seenRoutes = [];
    foreach ([
        [$indexUri, $dirs['laravel_public_dir'] . '/index.php'],
        [$installUri, $dirs['current_dir'] . '/install.php'],
        [$deployUri, $dirs['current_dir'] . '/deploy.php'],
    ] as [$uri, $scriptPath]) {
        if (isset($seenRoutes[$uri])) {
            continue;
        }
        $seenRoutes[$uri] = true;
        $phpRoutes[] = 'location = ' . $quoteConfigValue($uri) . " {\n"
            . "    include fastcgi_params;\n"
            . '    fastcgi_param SCRIPT_FILENAME ' . $quoteConfigValue($scriptPath) . ";\n"
            . "    fastcgi_pass 127.0.0.1:9000; # Replace with this server's PHP-FPM socket or upstream.\n"
            . '}';
    }

    $appLocation = $quoteConfigValue($appPath . '/');
    $publicLocation = $quoteConfigValue($appPath . '/public');
    $phpRegex = '^' . preg_quote($appPath, '~') . '/.*\.php(?:/|$)';
    $rootRedirect = 'location = ' . $quoteConfigValue($appPath)
        . ' { return 301 ' . $quoteConfigValue($appPath . '/') . '; }';

    return "# Add inside the existing server { ... } block.\n"
        . "# Put the PHP-deny location before any general PHP handler.\n"
        . $rootRedirect . "\n\n"
        . implode("\n\n", $phpRoutes) . "\n\n"
        . 'location = ' . $publicLocation . " { return 404; }\n"
        . 'location ^~ ' . $quoteConfigValue($appPath . '/public/') . " { return 404; }\n\n"
        . 'location ~ ' . $phpRegex . " { return 404; }\n\n"
        . 'location ' . $appLocation . " {\n"
        . '    alias ' . $quoteConfigValue(rtrim($dirs['laravel_public_dir'], '/') . '/') . ";\n"
        . '    try_files $uri $uri/ ' . $indexUri . '?$query_string;' . "\n"
        . '}';
}

function htaccess_file($webpath = '/')
{
    if (!str_starts_with($webpath, '/'))
        $webpath = '/' . $webpath;

    $htaccessfile = <<<'EOD'
    # Enable rewrite engine
    RewriteEngine On
    RewriteBase ####WEBPATH####

    # -------------------------------------------------------
    # Allow install.php and deploy.php to be accessed directly
    # -------------------------------------------------------
    RewriteCond %{REQUEST_FILENAME} -f
    RewriteRule ^((?:public/)?(?:install|deploy)\.php)$ $1 [END]

    # -------------------------------------------------------
    # Security: Deny access to sensitive folders
    # -------------------------------------------------------
    # Prevent access to internal project folders
    RewriteRule ^(vendor|node_modules|\.git|\.env) - [F,L,NC]
    RewriteRule (^|/)\.deploy(?:[-.]|$) - [F,L,NC]

    # Prevent direct access to the /public folder itself
    RewriteRule ^public(/.*)?$ - [F,L,NC]

    # -------------------------------------------------------
    # Serve existing files from /public
    # -------------------------------------------------------
    # If the file or directory exists inside "public", serve it directly
    RewriteCond %{REQUEST_URI} "^(####WEBPATHESC####)(.+)$"
    RewriteCond "%{DOCUMENT_ROOT}%1/public/%2" -f [OR]
    RewriteCond "%{DOCUMENT_ROOT}%1/public/%2" -d
    RewriteRule ^(.*)$ public/$1 [END]

    # -------------------------------------------------------
    # Route all other requests to /public/index.php
    # -------------------------------------------------------
    RewriteRule ^.*$ public/index.php [END]
    EOD;

    $htaccessfile = str_replace('####WEBPATH####', $webpath, $htaccessfile);
    $htaccessfile = str_replace('####WEBPATHESC####', str_replace('/', '\/', $webpath), $htaccessfile);
    return $htaccessfile;
}
