FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    python3 \
    python3-pip \
    tesseract-ocr \
    tesseract-ocr-eng \
    poppler-utils \
    libsqlite3-dev \
    && docker-php-ext-install pdo pdo_mysql pdo_sqlite \
    && pip3 install --no-cache-dir --break-system-packages \
       pypdf pdfplumber pypdfium2 pytesseract pillow opencv-python-headless \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Enable .htaccess protection for /uploads, /config, /database, /includes, /algo
RUN sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf

COPY docker/php-uploads.ini /usr/local/etc/php/conf.d/99-scholarlocal.ini
COPY . /var/www/html/
RUN chmod +x /var/www/html/docker/start.sh \
    && chown -R www-data:www-data /var/www/html/database /var/www/html/uploads

EXPOSE 80
CMD ["/var/www/html/docker/start.sh"]