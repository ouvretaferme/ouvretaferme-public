<?php
/**
 * Close expired user accounts, then forget the name of people without an account removed from a team for years
 *
 */
new Page()
	->cron('index', function($data) {

		user\DropLib::closeExpired();
		user\UserLib::forgetClosed();

	}, interval: '0 6 * * *');
?>
