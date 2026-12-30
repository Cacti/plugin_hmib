#!/bin/sh
# hmib-sysdescr - publish the distribution in the Net-SNMP sysDescr for HMIB.
#
# Writes "sysdescr <uname -snrvm> [os=<ID> <VERSION_ID>]" so the HMIB OS Types
# can tell apart distributions that share a kernel (RHEL, Rocky, Alma, RLC,
# Oracle Linux RHCK, SLES and Leap). The uname part is kept, so the kernel
# based OS Types still match.
#
# Install:
#   install -m 0755 hmib-sysdescr.sh /usr/local/sbin/hmib-sysdescr
#   echo 'includeFile /etc/snmp/hmib-sysdescr.conf' >> /etc/snmp/snmpd.conf
#   mkdir -p /etc/systemd/system/snmpd.service.d
#   printf '[Service]\nExecStartPre=/usr/local/sbin/hmib-sysdescr\n' \
#       > /etc/systemd/system/snmpd.service.d/hmib-sysdescr.conf
#   systemctl daemon-reload && systemctl restart snmpd
#
# The file is rebuilt each time snmpd starts, so a new kernel or a minor
# release upgrade is picked up on the next reboot or snmpd restart. Remove any
# other sysdescr/sysDescr line from snmpd.conf.

set -eu

out=${1:-/etc/snmp/hmib-sysdescr.conf}

if [ -r /etc/os-release ]; then
	. /etc/os-release
elif [ -r /usr/lib/os-release ]; then
	. /usr/lib/os-release
fi

id=$(printf '%s' "${ID:-unknown}" | tr '_' '-')
ver=${VERSION_ID:-${VERSION_CODENAME:-0}}

case "$id" in
	centos)
		case "${NAME:-}" in *Stream*) id=centos-stream ;; esac ;;
	almalinux)
		case "${NAME:-}" in *Kitten*) id=almalinux-kitten ;; esac ;;
	rocky)
		# Rocky Linux from CIQ keeps Rocky compatible release files.
		[ -e /etc/ciq-release ] && id=rlc ;;
esac

tmp=$(mktemp "${out}.XXXXXX")
printf 'sysdescr %s [os=%s %s]\n' "$(uname -snrvm)" "$id" "$ver" > "$tmp"
chmod 0644 "$tmp"
mv -f "$tmp" "$out"

if command -v restorecon >/dev/null 2>&1; then
	restorecon "$out" 2>/dev/null || :
fi
