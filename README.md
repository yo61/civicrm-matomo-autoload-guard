# civicrm-matomo-autoload-guard

A WordPress must-use plugin that stops CiviCRM's schema autoloader fataling when the Matomo
WordPress plugin shuts down in the same request.

## The problem

CiviCRM registers `CiviMix\Schema\loadClass` as an autoloader. It delegates to
`$GLOBALS['CiviMixSchema']->loadClass()`. At the end of a request, Matomo's
`FrontController::__destruct()` calls `class_exists('Piwik\Profiler')`, which runs every
registered autoloader. By then the global can be null, and the request dies with:

```text
Call to a member function loadClass() on null
```

The fatal corrupts Matomo's archive API response, so archiving reports errors.

## What the plugin does

1. Once CiviCRM has registered its autoloader, the plugin replaces it with a wrapper. It
   checks at priority 99 on `plugins_loaded`, `init` and `admin_init`. The wrapper ignores
   classes outside the `CiviMix\` namespace and calls the original for the rest inside
   `try/catch (\Throwable)`.
2. It registers a shutdown function as the plugin loads. PHP runs shutdown functions
   before it destroys objects, so this runs before Matomo's destructor. It unregisters
   CiviCRM's autoloader and replaces a null `$GLOBALS['CiviMixSchema']` with a stub.

CiviCRM's own class loading is unchanged. The plugin only affects classes the schema
autoloader was never meant to handle.

Checking only at `plugins_loaded` does not work. CiviCRM registers the autoloader later
than that, so there is nothing to replace yet.

## Install

Copy `yo61-civicrm-matomo-autoload-guard.php` into `wp-content/mu-plugins/`. Must-use
plugins load on every request and cannot be deactivated from wp-admin. Test on a staging
copy first:

1. Confirm CiviCRM admin, contact and CiviMail pages still load.
2. Re-run archiving from Matomo's diagnostics troubleshooting tab.
3. Check the `loadClass() on null` errors are gone.

## When you no longer need it

This is a workaround. Remove it when either fix lands upstream:

- Matomo catches `Throwable` in `FrontController::__destruct()`.
- CiviCRM hardens the schema autoloader.

You also don't need it if Matomo runs as a standalone install rather than inside
WordPress, because then the two never share a request.

## Licence

GPL-2.0-or-later, the same as WordPress. See `LICENSE`.
