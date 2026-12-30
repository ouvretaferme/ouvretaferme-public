<?php
namespace user;

/**
 * Les professionnels connectés que l'administration compte, aujourd'hui et en trente jours. Le total compte des
 * comptes et non des rôles : un compte qui en a plusieurs n'y entre qu'une fois, et un client n'y entre pas.
 *
 * Les autres comptes de la base entrent dans les mêmes chiffres : chaque cas lit donc ce qu'il ajoute.
 *
 * Lancement : dev/test package=user file=UserStats
 */
class UserStatsTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return User::model();
	}

	public function testAnAccountCountsOnce(): void {

		foreach([
			'un producteur' => [['roleProducer' => TRUE], ['producer' => 1, 'teacher' => 0, 'consultant' => 0, 'member' => 1]],
			'un producteur qui enseigne' => [['roleProducer' => TRUE, 'roleTeacher' => TRUE], ['producer' => 1, 'teacher' => 1, 'consultant' => 0, 'member' => 1]],
			'un compte à trois rôles' => [['roleProducer' => TRUE, 'roleTeacher' => TRUE, 'roleConsultant' => TRUE], ['producer' => 1, 'teacher' => 1, 'consultant' => 1, 'member' => 1]],
			'un conseiller' => [['roleConsultant' => TRUE], ['producer' => 0, 'teacher' => 0, 'consultant' => 1, 'member' => 1]],
			'un client seul' => [['roleCustomer' => TRUE], ['producer' => 0, 'teacher' => 0, 'consultant' => 0, 'member' => 0]]
		] as $case => [$roles, $expected]) {

			$this->assertEquals([$expected, $expected], $this->getAdded($roles, \Clock::datetime()), $case.', connecté aujourd\'hui');

		}

	}

	public function testThePeriodBoundsTheCount(): void {

		$none = ['producer' => 0, 'teacher' => 0, 'consultant' => 0, 'member' => 0];
		$one = ['producer' => 1, 'teacher' => 0, 'consultant' => 0, 'member' => 1];

		foreach([
			'avant-hier' => ['-2 days', $none, $one],
			'il y a vingt-neuf jours' => ['-29 days', $none, $one],
			'il y a trente et un jours' => ['-31 days', $none, $none]
		] as $case => [$ping, $daily, $active]) {

			$this->assertEquals([$daily, $active], $this->getAdded(['roleProducer' => TRUE], date('Y-m-d H:i:s', \Clock::shift($ping))), 'un producteur connecté '.$case);

		}

	}

	/** Ce qu'un compte ajoute aux deux relevés, celui du jour puis celui des trente jours. */
	private function getAdded(array $roles, string $ping): array {

		$before = $this->getStats();
		$this->createUser($roles, $ping);
		$after = $this->getStats();

		return array_map(function($statsBefore, $statsAfter) {

			$added = [];

			foreach(['producer', 'teacher', 'consultant', 'member'] as $key) {
				$added[$key] = ($statsAfter[$key] ?? 0) - ($statsBefore[$key] ?? 0);
			}

			return $added;

		}, $before, $after);

	}

	private function getStats(): array {
		return [new UserLib()->getDailyUsersStats(), new UserLib()->getActiveUsersStats()];
	}

	private function createUser(array $roles, string $ping): void {

		$eUser = new User($roles + [
			'firstName' => 'zzTest',
			'lastName' => 'Relevé',
			'email' => 'zztest.stats.'.uniqid().'@example.org',
			'visibility' => User::PUBLIC,
			'roleCustomer' => FALSE,
			'roleProducer' => FALSE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		UserLib::create($eUser);

		User::model()->update($eUser, ['ping' => $ping]);

	}

}
?>
