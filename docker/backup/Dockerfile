# Nova backup: nightly database + wp-content backups with a real restore test.
# Same MariaDB version as the db service, so dumps and the test import always match the server.
FROM mariadb:11.4

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends jq age rclone ca-certificates; \
    rm -rf /var/lib/apt/lists/*; \
    jq --version; age --version; rclone version | head -1

COPY nova-backup.sh /usr/local/bin/nova-backup
RUN chmod 0755 /usr/local/bin/nova-backup && bash -n /usr/local/bin/nova-backup

# The base image's entrypoint starts a MariaDB server; this image only runs the backup tool.
ENTRYPOINT []
CMD ["nova-backup", "schedule"]
