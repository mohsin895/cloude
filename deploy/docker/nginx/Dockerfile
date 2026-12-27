# nginx with the API's public/ directory baked in so static files and index.php resolve (PHP itself runs in the api container).
FROM nginx:1.27-alpine
COPY deploy/docker/nginx/nginx.conf /etc/nginx/templates/nginx.conf.template
COPY deploy/docker/nginx/snippets /etc/nginx/snippets
COPY apps/api/public /var/www/api/public
ENV NGINX_ENVSUBST_FILTER=NELSIS_ NGINX_ENVSUBST_OUTPUT_DIR=/etc/nginx
# Official image renders /etc/nginx/templates/*.template into NGINX_ENVSUBST_OUTPUT_DIR (here: /etc/nginx/nginx.conf)
