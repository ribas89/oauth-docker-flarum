#!/usr/bin/with-contenv sh
# shellcheck shell=sh

CRONTAB_PATH="/var/spool/cron/crontabs"
CRON_ENABLED="${CRON_ENABLED:-1}"
CRON_SCHEDULE="${CRON_SCHEDULE:-* * * * *}"

if [ "$CRON_ENABLED" != "1" ]; then
  echo "Flarum scheduler disabled (CRON_ENABLED=$CRON_ENABLED)"
  exit 0
fi

echo ">>"
echo ">> Flarum scheduler enabled in this container"
echo ">>"

rm -rf "${CRONTAB_PATH}"
mkdir -p "${CRONTAB_PATH}"
touch "${CRONTAB_PATH}/flarum"

echo "Creating Flarum scheduler cron task with the following period fields: $CRON_SCHEDULE"
echo "${CRON_SCHEDULE} sh /usr/local/bin/flarum_scheduler" >> "${CRONTAB_PATH}/flarum"

chmod 0755 "${CRONTAB_PATH}"
chmod 0644 "${CRONTAB_PATH}/flarum"

mkdir -p /etc/services.d/cron

cat > /etc/services.d/cron/run <<EOL
#!/usr/bin/execlineb -P
with-contenv
exec busybox crond -f -L /dev/stdout -c ${CRONTAB_PATH}
EOL

chmod +x /etc/services.d/cron/run