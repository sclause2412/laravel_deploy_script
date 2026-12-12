# Laravel automatic installation and deploy

This tool tries to install an automatic deployment solution for your GitHub repository with a Laravel app.

It is always annoying to me if I have a Laravel project which I want to deploy to a server which does not natively support automatic Laravel deployment. In my case I was using an own VPS with Cloudpanel installed. Everytime when I install or update a Laravel application I have either to generate all files on a local computer and then update the server with FTP, or I have to login to the server with SSH and do it there manually. Therefore, I created this little tool to do this for me automatically.

Currently this tool supports installation only for things I need, so maybe some features are currently missing (but they may come in future).

## Usage

- Download the latest version from the [Releases](https://github.com/sclause2412/laravel_deploy_script/releases) page.
- Create a new website on your webserver using the folder `public` as root for your website (this is the default folder for Laravel).
- Upload the [install.php](install.php) file to the `public` folder.
- Run the installation on any browser (e.g. https://example.com/install.php)

On the first visit, set an installer password of at least 8 characters. The first visitor can claim the installer, so open it yourself immediately after uploading. Use HTTPS!

### Limited setup

In case your webserver is limited, e.g.

- webroot folder has different name (e.g. htdocs)
- you are not allowed to put files outside the webroot folder
- you cannot use subdomains but require to run Laravel app in a subfolder (e.g. https://example.com/laravelapp)

you may still use this script and it will generate / modify some files to make the setup work as good as possible.

Just place the install file in the webroot folder or any subfolder you want and call it in the browser.

For example, if the existing website uses `/var/www/html/public` as its document root and the Laravel app should be available at `/projectx`, create `/var/www/html/public/projectx` and place `install.php` there. After checkout, the installer detects Laravel's `public` directory and offers to move `install.php` and its authentication file into it. If accepted, the project root and `storage` stay in `/var/www/html/public/projectx`; on Apache, a rewrite helper routes requests under `/projectx` internally to the Laravel `public` directory and blocks direct `/projectx/public` URLs.

The installer displays the detected web server on the initial overview. It does not create `.htaccess` files when Nginx is detected; the later installation screens show a sample Nginx `server`-block configuration for the detected paths. Adjust its PHP-FPM socket or upstream and validate it with `nginx -t`. Nginx configuration is not modified automatically. The generated rewrite helper is for Apache 2.4 with `mod_rewrite` and `.htaccess` overrides enabled. Server aliases are not configured automatically. Check subdirectory URLs and Livewire requests/assets on the target server; this project does not include a special Livewire workaround.

### Requirements

To use the automatic installation and deployment your server must have installed:

- PHP 8.0 or higher, with `proc_open` enabled and the PHP extensions required by Laravel
- PHP CLI matching the PHP version used by the website
- Composer 2
- GIT 2 or higher
- npm (Node) only if the Laravel project has a `build` script in `package.json`
- SSH client and a deployment key (if using a private repository); GitHub's host key must also be verified and present in `known_hosts`

## Changelog

See the latest changes in the [Changelog file](CHANGELOG.md).

## Contribute

- All development is based on the *main* branch
- If you find an issue please report it by creating an issue here
- Before creating a pull request please create an issue

**I'm very thankful for everyone who supports this little project.**

## License

This software is licensed under GPLv3, see [license file](LICENSE).
