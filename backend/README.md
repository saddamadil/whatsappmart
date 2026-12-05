# Backend (Laravel 13)

See the project README one level up. Common commands (inside the backend container or locally):

```bash
php artisan migrate                 # run migrations
php artisan admin:create            # create the single administrator (no public sign-up)
php artisan admin:create --reset    # reset the administrator password
php artisan test                    # test suite (MySQL database wme_test)
php artisan horizon --environment=local
./vendor/bin/pint                   # code style
```
