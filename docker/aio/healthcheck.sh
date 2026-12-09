#!/bin/sh
[ -e /run/pms/ready ] && curl -fsS -o /dev/null --max-time 4 "http://127.0.0.1:$(cat /run/pms/nginx.port)/"
