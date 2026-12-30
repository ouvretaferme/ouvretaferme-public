<?php
/**
 * `QueueTest` registers this observer for the time of a case: `queueObserver` is no package of the repository. Loaded
 * by `require_once` from `Queue.t.php`, the launcher taking only the `.t.php` files.
 */
namespace queueObserver;

class QueueObserverLib {

	public static ?\Closure $listener = NULL;

	public static function taskStarted(\queue\Task $eTask): void {

		$listener = self::$listener;
		$listener($eTask);

	}

}
?>
