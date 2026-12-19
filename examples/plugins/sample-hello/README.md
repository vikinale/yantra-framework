# Sample Hello plugin

A minimal plugin that exercises every contribution point of the Yantra plugin system.

| Contribution | File |
|---|---|
| Web route `GET /sample-hello` | `routes/web.php` |
| Controller and service | `src/Http/HelloController.php`, `src/Greeter.php` |
| Service binding | `config/di.php` |
| View `sample-hello::hello` | `views/hello.php` |
| Hook listener `sample_hello.greet` | `hooks.php` |
| Translations | `lang/en.json`, `lang/mr.json` |
| Lifecycle handlers | `src/Lifecycle/*.php` |

Install into a project:

    plugins/sample-hello/   <- copy this folder
    yantra plugin:install sample-hello
    yantra plugin:enable sample-hello
