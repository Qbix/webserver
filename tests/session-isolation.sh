#!/usr/bin/env bash
#
# Regression test: nothing from one visitor's session reaches the next request.
# Persistent workers and --workers=0 serve many requests from one process.
#
cd "$(dirname "$0")/.." || exit 1
D=$(mktemp -d); PORT=${PORT:-18931}; pass=0; fail=0; P=
trap '[ -n "$P" ] && kill $P 2>/dev/null; rm -rf "$D"' EXIT
mkdir "$D/web"
cat > "$D/web/write.php" <<'PHP'
<?php session_start(); $_SESSION['user'] = 'alice'; echo session_id();
PHP
cat > "$D/web/peek.php" <<'PHP'
<?php $before = isset($_SESSION) ? 'set' : 'unset'; $id = session_id();
session_start();
echo "before=$before id=" . ($id === '' ? 'none' : 'leftover')
	. " user=" . (isset($_SESSION['user']) ? $_SESSION['user'] : 'none');
PHP
cat > "$D/web/bad.php" <<'PHP'
<?php http_response_code(412); echo 'no';
PHP
cat > "$D/web/static.php" <<'PHP'
<?php
if (!class_exists('Isolation_Memo', false)) {
	class Isolation_Memo { static $who = null; }
	class Isolation_Handler extends SessionHandler {
		#[\ReturnTypeWillChange]
		function write($id, $data) { // application code that fills a cache
			if (Isolation_Memo::$who === null) Isolation_Memo::$who = 'previous';
			return parent::write($id, $data);
		}
	}
}
echo 'memo=', isset($_GET['set']) ? 'x' : (Isolation_Memo::$who === null ? 'none' : Isolation_Memo::$who);
if (isset($_GET['set'])) {
	session_set_save_handler(new Isolation_Handler(), false);
	session_start(); $_SESSION['n'] = 1;
}
PHP
echo '{"Q":{"webserver":{"forkPerRequest":true}}}' > "$D/fork.json"
echo '{"Q":{"compat":{"skipSourceCodeTransform":true}}}' > "$D/native.json"
get() { curl -s --noproxy localhost --max-time 5 "$@"; }
run() {
	label=$1; shift
	php qbixserver.php --root="$D/web" --port=$PORT "$@" > "$D/server.log" 2>&1 & P=$!
	for i in $(seq 1 50); do get -o /dev/null http://localhost:$PORT/peek.php && break; sleep 0.2; done
	sid=$(get http://localhost:$PORT/write.php)
	out=$(get http://localhost:$PORT/peek.php)
	if [ "$out" = "before=unset id=none user=none" ]; then echo "  ok   $label: stranger sees nothing"; pass=$((pass+1))
	else echo "  FAIL $label: stranger got $out"; fail=$((fail+1)); fi
	# Native ext/session cannot read cookies under the CLI SAPI, so resuming
	# is only checked where the compat layer handles sessions.
	get -o /dev/null http://localhost:$PORT/bad.php
	code=$(get -o /dev/null -w '%{http_code}' http://localhost:$PORT/peek.php)
	if [ "$code" = 200 ]; then echo "  ok   $label: error status does not carry over"; pass=$((pass+1))
	else echo "  FAIL $label: next request got status $code"; fail=$((fail+1)); fi
	get -o /dev/null "http://localhost:$PORT/static.php?set=1"
	out=$(get http://localhost:$PORT/static.php)
	if [ "$out" = "memo=none" ]; then echo "  ok   $label: statics filled while saving are reset"; pass=$((pass+1))
	else echo "  FAIL $label: next request got $out"; fail=$((fail+1)); fi
	if [ "$label" = "native sessions" ]; then kill $P; wait $P 2>/dev/null; P=; return; fi
	out=$(get -H "Cookie: PHPSESSID=$sid" http://localhost:$PORT/peek.php)
	case $out in *user=alice) echo "  ok   $label: owner keeps the session"; pass=$((pass+1));;
	*) echo "  FAIL $label: owner got $out"; fail=$((fail+1));; esac
	kill $P; wait $P 2>/dev/null; P=
}
echo "Qbix Server: session isolation"
run "persistent workers"
run "workers=0" --workers=0
run "fork per request" --config="$D/fork.json"
run "native sessions" --config="$D/native.json" --workers=1
echo "  passed: $pass  failed: $fail"
[ $fail -eq 0 ]
