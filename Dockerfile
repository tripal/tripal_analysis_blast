ARG drupalversion='dev-main'
ARG phpversion='8.5'
ARG pgsqlversion='18'
ARG buildplatform='linux/amd64'
FROM --platform=${buildplatform} tripalproject/tripaldocker:drupal${drupalversion}-php${phpversion}-pgsql${pgsqlversion}

## Redefine the global args so that they are within the build scope.
ARG drupalversion

LABEL org.opencontainers.image.source='https://github.com/tripal/tripal_analysis_blast'
LABEL org.opencontainers.image.description='Provides a demonstration of the Tripal Analysis Blast module installed in the most recent version of Tripal 4'
LABEL org.opencontainers.image.licenses='GPL-3.0-or-later'

COPY . /var/www/drupal/web/modules/contrib/tripal_analysis_blast

WORKDIR /var/www/drupal

## Set correct config based on versions.
RUN cd web/modules/contrib/tripal_analysis_blast \
  && rm -f ./phpunit.xml \
  && bash /var/www/drupal/web/modules/contrib/tripal/set_phpunit_config.sh

## Enable module
RUN service postgresql start \
  && case "$drupalversion" in \
    11.4*) \
      drush en tripal_analysis_blast --yes ;; \
    *) \
     /var/www/drupal/vendor/bin/dr en tripal_analysis_blast --no-interaction ;; \
  esac \
  && service postgresql stop

## Set files directory permissions
RUN chown -R www-data:www-data /var/www/drupal \
  && chmod 775 -R /var/www/drupal/web/sites/default/files \
  && usermod -g www-data root
