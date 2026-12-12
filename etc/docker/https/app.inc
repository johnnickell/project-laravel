root /app/public;
location / {
    try_files $uri @laravel;
}
location ~ \.php(?:/|$) { return 404; }
location ~ /\. { return 404; }
location @laravel {
    include /etc/fight-nginx/laravel.inc;
    fastcgi_param HTTP_AUTHORIZATION $http_authorization if_not_empty;
    fastcgi_param HTTP_X_CSRF_PROOF $http_x_csrf_proof if_not_empty;
    fastcgi_param HTTP_CONTENT_ENCODING $http_content_encoding if_not_empty;
    fastcgi_param HTTP_X_HTTP_METHOD_OVERRIDE $http_x_http_method_override if_not_empty;
    fastcgi_param HTTP_X_METHOD_OVERRIDE $http_x_method_override if_not_empty;
}
