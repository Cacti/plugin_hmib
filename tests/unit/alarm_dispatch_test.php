<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The outbox dispatcher of includes/alarms.php with a mocked database.
 */

require_once __DIR__ . '/../../includes/alarms.php';

beforeEach(function () {
	hmib_test_reset_db_mocks();
	unset($GLOBALS['__test_pdo'], $GLOBALS['database_sessions']);
	$GLOBALS['__test_db_calls']        = array();
	$GLOBALS['__test_cacti_log']       = array();
	$GLOBALS['__test_disabled_plugins'] = array();
});

afterEach(function () {
	hmib_test_reset_db_mocks();
	$GLOBALS['__test_disabled_plugins'] = array();
	unset($GLOBALS['__test_hooks']);
});

function hmib_test_dispatch_row(int $id, string $transition = 'raised', array $over = array()): array {
	return $over + array(
		'id'         => $id,
		'alarm_id'   => $id,
		'host_id'    => 7,
		'transition' => $transition,
		'payload'    => json_encode(array('alarm_key' => 'hmib:7:cpu', 'episode_id' => '1', 'event_id' => 'e' . $id)),
		'attempts'   => 0,
		'created_ts' => time(),
	);
}

function hmib_test_pending(array $rows): void {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarm_outbox', $rows);
}

// The stored state of the raise that precedes an updated or recovered row.
function hmib_test_raise_state(string $state): void {
	hmib_test_mock_db('db_fetch_row_prepared', "transition = 'raised'", array('id' => 0, 'state' => $state));
}

/** @return array<int, array> Outbox outcome writes: state, attempts, last_error, email, id. */
function hmib_test_outcomes(): array {
	$out = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (strpos($call['sql'], 'UPDATE plugin_hmib_alarm_outbox') === 0) {
			$out[] = $call['params'];
		}
	}

	return $out;
}

function hmib_test_alarm_writes(string $needle): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) use ($needle) {
		return strpos($call['sql'], 'UPDATE plugin_hmib_alarms') === 0 && strpos($call['sql'], $needle) !== false;
	}));
}

/** The log lines about single rows, without the summary of the run. */
function hmib_test_row_logs(): array {
	return preg_grep('/Alarm delivery for/', $GLOBALS['__test_cacti_log'], PREG_GREP_INVERT);
}

$no_maint = function () {
	return false;
};

it('marks rows delivered on accepted and already_accepted', function () use ($no_maint) {
	hmib_test_pending(array(hmib_test_dispatch_row(1), hmib_test_dispatch_row(2)));
	$statuses = array('accepted', 'already_accepted');

	$result = hmib_alarms_dispatch(1, function (array $event) use (&$statuses) {
		return array('status' => array_shift($statuses), 'event' => $event);
	}, $no_maint);

	expect($result)->toBe(array('delivered' => 2, 'suppressed' => 0, 'skipped' => 0, 'failed' => 0, 'retry' => 0));
	expect(array_column(hmib_test_outcomes(), 0))->toBe(array('delivered', 'delivered'));
	expect(hmib_test_alarm_writes('raise_delivered = 1'))->toHaveCount(2);
});

it('suppresses raised and updated during maintenance and records it on the alarm', function () {
	hmib_test_pending(array(hmib_test_dispatch_row(1), hmib_test_dispatch_row(2, 'updated')));
	$sent = 0;

	$result = hmib_alarms_dispatch(1, function () use (&$sent) {
		$sent++;
	}, function (int $host_id) {
		return $host_id === 7;
	});

	expect($sent)->toBe(0);
	expect($result['suppressed'])->toBe(2);
	expect(array_column(hmib_test_outcomes(), 0))->toBe(array('suppressed', 'suppressed'));
	expect(hmib_test_alarm_writes('suppressed = 1'))->toHaveCount(2);
});

it('sends recovered after a delivered raise even when suppressed now', function () {
	hmib_test_pending(array(hmib_test_dispatch_row(1, 'recovered')));
	hmib_test_raise_state('delivered');

	$result = hmib_alarms_dispatch(1, function () {
		return array('status' => 'accepted');
	}, function () {
		return true;
	});

	expect($result['delivered'])->toBe(1);
	expect($result['suppressed'])->toBe(0);
});

it('suppresses recovered when its raise was suppressed', function () use ($no_maint) {
	hmib_test_pending(array(hmib_test_dispatch_row(1, 'recovered'), hmib_test_dispatch_row(2, 'updated')));
	hmib_test_raise_state('suppressed');
	$sent = 0;

	$result = hmib_alarms_dispatch(1, function () use (&$sent) {
		$sent++;
	}, $no_maint);

	expect($sent)->toBe(0);
	expect($result['suppressed'])->toBe(2);
});

it('re-arms a suppressed alarm once its maintenance ends', function () use ($no_maint) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarms', array(array('id' => 3, 'host_id' => 7)));

	hmib_alarms_dispatch(1, function () {
	}, function () {
		return true;
	});
	expect(hmib_test_alarm_writes("status = 'cleared'"))->toBe(array());

	hmib_alarms_dispatch(1, function () {
	}, $no_maint);
	expect(hmib_test_alarm_writes("status = 'cleared'")[0]['params'])->toBe(array(3));
});

it('skips rows when Alarm Manager is not enabled and logs them', function () use ($no_maint) {
	$GLOBALS['__test_disabled_plugins'] = array('alarmmanager');
	hmib_test_pending(array(hmib_test_dispatch_row(1)));
	$sent = 0;

	$result = hmib_alarms_dispatch(1, function () use (&$sent) {
		$sent++;
	}, $no_maint);

	expect($sent)->toBe(0);
	expect($result['skipped'])->toBe(1);
	expect(hmib_test_outcomes()[0][0])->toBe('skipped');
	expect(hmib_test_row_logs())->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('hmib:7:cpu');
});

it('retries failures and gives up after 24 hours with one log line', function () use ($no_maint) {
	hmib_test_pending(array(
		hmib_test_dispatch_row(1, 'raised', array('attempts' => 4)),
		hmib_test_dispatch_row(2, 'raised', array('created_ts' => time() - 86401)),
		hmib_test_dispatch_row(3),
	));

	$result = hmib_alarms_dispatch(1, function (array $event) {
		if ($event['event_id'] === 'e3') {
			throw new RuntimeException('hook blew up');
		}

		return array('status' => 'failed', 'error' => 'storage_failure');
	}, $no_maint);

	expect($result['retry'])->toBe(2);
	expect($result['failed'])->toBe(1);
	expect(hmib_test_outcomes())->toBe(array(
		array('pending', 5, 'storage_failure', '', 1),
		array('failed', 1, 'storage_failure', '', 2),
		array('pending', 1, 'hook blew up', '', 3),
	));
	expect(hmib_test_row_logs())->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toStartWith('HMIB: alarm delivery failed');
});

it('holds the later rows of an alarm while an earlier one waits for retry', function () use ($no_maint) {
	// Alarm Manager drops a sequence at or below the last one it saw.
	hmib_test_pending(array(hmib_test_dispatch_row(1), hmib_test_dispatch_row(2, 'recovered', array('alarm_id' => 1))));
	$sent = 0;

	hmib_alarms_dispatch(1, function () use (&$sent) {
		$sent++;

		return array('status' => 'failed');
	}, $no_maint);

	expect($sent)->toBe(1);
	expect(hmib_test_outcomes())->toHaveCount(1);
});

it('only sends rows for its own poller', function () use ($no_maint) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarm_outbox', function ($sql, $params) {
		return $params === array(3) && strpos($sql, 'poller_id = ?') !== false && strpos($sql, 'LIMIT 500') !== false
			? array(hmib_test_dispatch_row(1)) : array();
	});
	$submit = function () {
		return array('status' => 'accepted');
	};

	expect(hmib_alarms_dispatch(2, $submit, $no_maint)['delivered'])->toBe(0);
	expect(hmib_alarms_dispatch(3, $submit, $no_maint)['delivered'])->toBe(1);
});

it('never submits inside a transaction', function () use ($no_maint) {
	hmib_test_pending(array(hmib_test_dispatch_row(1)));
	$open = array();

	// A caller holding a transaction open: nothing is sent or written.
	hmib_test_mock_db('db_fetch_cell', 'VERSION()', '11.4.0-MariaDB');
	hmib_test_mock_db('db_fetch_cell', '@@in_transaction', 1);
	$GLOBALS['__test_db_calls'] = array();

	$result = hmib_alarms_dispatch(1, function () use (&$open) {
		$open[] = true;
	}, $no_maint);

	expect($open)->toBe(array());
	expect(array_sum($result))->toBe(0);
	expect(hmib_test_outcomes())->toBe(array());
});

it('suppresses the rows of a Device maint says is in maintenance', function () {
	$asked = array();
	// maint 1.3 and 2.x answer through this hook, and only for one Device here
	$GLOBALS['__test_hooks'] = array('is_device_in_maintenance' => array(function ($host_id) use (&$asked) {
		$asked[] = $host_id;

		return $host_id === 7;
	}));
	hmib_test_pending(array(hmib_test_dispatch_row(1), hmib_test_dispatch_row(2, 'raised', array('host_id' => 8))));

	$result = hmib_alarms_dispatch(1, function () {
		return array('status' => 'accepted');
	});

	expect($result['suppressed'])->toBe(1);
	expect($result['delivered'])->toBe(1);
	expect(array_values(array_unique($asked)))->toBe(array(7, 8));
});

it('suppresses nothing, warning once per process, when no plugin answers the maintenance hook', function () {
	unset($GLOBALS['hmib_maint_warned']);
	$GLOBALS['__test_hooks'] = array();
	$submit = function () {
		return array('status' => 'accepted');
	};

	// with no answer the hook hands the host id back: not a yes
	hmib_test_pending(array(hmib_test_dispatch_row(1), hmib_test_dispatch_row(2)));
	expect(hmib_alarms_dispatch(1, $submit)['delivered'])->toBe(2);
	hmib_alarms_dispatch(1, $submit);

	expect(preg_grep('/maint/', $GLOBALS['__test_cacti_log']))->toHaveCount(1);
});

it('does not ask maint while it is disabled', function () {
	unset($GLOBALS['hmib_maint_warned']);
	$GLOBALS['__test_disabled_plugins'] = array('maint');
	$GLOBALS['__test_hooks'] = array('is_device_in_maintenance' => array(function () {
		throw new RuntimeException('must not ask');
	}));
	hmib_test_pending(array(hmib_test_dispatch_row(1)));

	$result = hmib_alarms_dispatch(1, function () {
		return array('status' => 'accepted');
	});

	expect($result['delivered'])->toBe(1);
	expect(preg_grep('/maint/', $GLOBALS['__test_cacti_log']))->toBe(array());
});

it('logs one line of counts per run, only when it handled a row', function () use ($no_maint) {
	hmib_alarms_dispatch(1, function () {
		return array('status' => 'accepted');
	}, $no_maint);
	expect($GLOBALS['__test_cacti_log'])->toBe(array());

	hmib_test_pending(array(hmib_test_dispatch_row(1), hmib_test_dispatch_row(2, 'raised', array('host_id' => 8)), hmib_test_dispatch_row(3)));
	$results = array('accepted', array('status' => 'failed', 'error' => 'invalid_event'));

	hmib_alarms_dispatch(1, function () use (&$results) {
		$result = array_shift($results);

		return is_array($result) ? $result : array('status' => $result);
	}, function (int $host_id) {
		return $host_id === 8;
	});

	expect(preg_grep('/Alarm delivery/', $GLOBALS['__test_cacti_log']))->toBe(array(1 => 'HMIB: Alarm delivery for Data Collector 1: 1 delivered, 1 suppressed, 0 skipped, 1 failed, 0 to retry'));
});

it('holds a recovery for 24 hours while Alarm Manager is off, after a delivered raise', function () use ($no_maint) {
	$GLOBALS['__test_disabled_plugins'] = array('alarmmanager');
	hmib_test_raise_state('delivered');
	hmib_test_pending(array(
		hmib_test_dispatch_row(1, 'recovered', array('attempts' => 2)),
		hmib_test_dispatch_row(2, 'recovered', array('created_ts' => time() - 86401)),
		hmib_test_dispatch_row(3, 'updated'),
		hmib_test_dispatch_row(4),
	));

	$result = hmib_alarms_dispatch(1, function () {
		throw new RuntimeException('must not submit');
	}, $no_maint);

	expect(hmib_test_outcomes())->toBe(array(
		array('pending', 2, '', '', 1),
		array('skipped', 0, '', '', 2),
		array('skipped', 0, '', '', 3),
		array('skipped', 0, '', '', 4),
	));
	expect($result['retry'])->toBe(1);
});

it('skips a recovery at once when its raise never arrived', function () use ($no_maint) {
	$GLOBALS['__test_disabled_plugins'] = array('alarmmanager');
	hmib_test_raise_state('skipped');
	hmib_test_pending(array(hmib_test_dispatch_row(1, 'recovered')));

	expect(hmib_alarms_dispatch(1, null, $no_maint)['skipped'])->toBe(1);
});

it('does nothing when the database read fails', function () use ($no_maint) {
	hmib_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_hmib_alarm', false);

	$result = hmib_alarms_dispatch(1, function () {
		return array('status' => 'accepted');
	}, $no_maint);

	expect(array_sum($result))->toBe(0);
	expect($GLOBALS['__test_db_calls'])->toBe(array());
	expect($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('fails permanent rejections at once and does not hold later rows', function () use ($no_maint) {
	hmib_test_pending(array(
		hmib_test_dispatch_row(1),
		hmib_test_dispatch_row(2, 'raised', array('alarm_id' => 1)),
		hmib_test_dispatch_row(3, 'raised', array('alarm_id' => 1, 'payload' => 'not json')),
		hmib_test_dispatch_row(4, 'raised', array('alarm_id' => 1)),
	));
	$errors = array('e1' => 'invalid_event', 'e2' => 'event_identity_conflict');

	$result = hmib_alarms_dispatch(1, function (array $event) use ($errors) {
		return isset($errors[$event['event_id']]) ? array('status' => 'failed', 'error' => $errors[$event['event_id']]) : array('status' => 'accepted');
	}, $no_maint);

	expect($result)->toBe(array('delivered' => 1, 'suppressed' => 0, 'skipped' => 0, 'failed' => 3, 'retry' => 0));
	expect(array_column(hmib_test_outcomes(), 2))->toBe(array('invalid_event', 'event_identity_conflict', 'invalid_payload', ''));
	expect(hmib_test_row_logs())->toHaveCount(3);
});

it('prunes only finished outbox rows, never alarms', function () {
	hmib_alarms_prune(0);
	expect($GLOBALS['__test_db_calls'])->toBe(array());

	hmib_alarms_prune(30);
	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_db_calls'][0]['sql'])->toStartWith('DELETE o FROM plugin_hmib_alarm_outbox AS o');
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(30));
});

it('keeps the mute read with a pending event when the rule is no longer available', function () use ($no_maint) {
	hmib_test_pending(array(hmib_test_dispatch_row(1, 'raised', array('notify' => ''))));

	expect(hmib_alarms_dispatch(1, fn () => array('status' => 'accepted'), $no_maint)['skipped'])->toBe(1);
	expect(hmib_test_outcomes())->toBe(array(array('skipped', 0, '', '', 1)));
});

it('holds an episode after a failed delivery history read and continues with other alarms', function (string $transition) use ($no_maint) {
	hmib_test_pending(array(
		hmib_test_dispatch_row(1, 'updated'),
		hmib_test_dispatch_row(2, 'recovered', array('alarm_id' => 1)),
		hmib_test_dispatch_row(3),
	));
	hmib_test_raise_state('skipped');
	hmib_test_mock_db('db_fetch_row_prepared', "transition = '$transition'", false);

	$result = hmib_alarms_dispatch(1, fn () => array('status' => 'accepted'), $no_maint);

	expect($result['retry'])->toBe(1);
	expect(hmib_test_outcomes())->toBe(array(array('delivered', 1, '', '', 3)));
})->with(array('raised', 'updated'));
