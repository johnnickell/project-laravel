# Only Horizon, not an alternate host for the application.
location = / { return 302 https://$server_name/horizon; }
location ~ ^/horizon(?:/|$) {
    include /etc/fight-nginx/laravel.inc;
    fastcgi_param FIGHT_HORIZON 1;
}
location / { return 404; }
