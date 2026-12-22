#!/bin/bash
# usage: capacity.sh SIMULATOR_HOST gated|sweep [devices] [parallel] [agents]
# Times snmpbulkwalk of one benchmark mode's tables from every simulated device
# (community benchNNNN, ports from 1161 spread as in bench_devices.php, 6 agents by default), without hmib.
export HOST=$1
export AGENTS=${5:-6}
case $2 in
	gated) export OIDS='.1.3.6.1.2.1.1 .1.3.6.1.2.1.25.1 .1.3.6.1.2.1.25.4.2 .1.3.6.1.2.1.25.5.1 .1.3.6.1.2.1.25.2.3 .1.3.6.1.2.1.25.3.2 .1.3.6.1.2.1.25.3.3' ;;
	sweep) export OIDS='.1.3.6.1.2.1.25.6.3' ;;
	*) echo "usage: $0 SIMULATOR_HOST gated|sweep [devices] [parallel] [agents]"; exit 1 ;;
esac

walk() {
	port=$((1161 + ($1 - 1 + ($1 - 1) / AGENTS) % AGENTS)); c=$(printf 'bench%04d' "$1"); total=0
	for o in $OIDS; do
		out=$(snmpbulkwalk -v2c -c "$c" -On -t 10 -r 2 "$HOST:$port" "$o") || { echo "FAIL $c $o"; return; }
		total=$((total + $(wc -l <<<"$out")))
	done
	echo "OK $c $total"
}
export -f walk

result=$(mktemp)
start=$(date +%s.%N)
seq 1 "${3:-500}" | xargs -P "${4:-50}" -I{} bash -c 'walk {}' > "$result" 2>/dev/null
end=$(date +%s.%N)
echo "mode=$2 devices=${3:-500} parallel=${4:-50} agents=$AGENTS seconds=$(awk "BEGIN{printf \"%.1f\", $end - $start}") ok=$(grep -c ^OK "$result") failed=$(grep -c ^FAIL "$result") varbinds=$(awk '/^OK/{s+=$3}END{print s}' "$result")"
rm -f "$result"
