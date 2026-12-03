web: php artisan serve --host=0.0.0.0 --port=${PORT:-8000}
worker: php artisan queue:work database --queue=tracking,default --tries=4 --backoff=30,120,600 --sleep=3 --timeout=30 --max-time=3600
scheduler: php artisan schedule:work
