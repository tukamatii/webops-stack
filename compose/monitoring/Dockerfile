FROM busybox:1.38.0-musl AS busybox

FROM twinproduction/gatus:v5.38.0
COPY --from=busybox /bin/busybox /bin/busybox
