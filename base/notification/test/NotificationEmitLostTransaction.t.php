<?php
namespace notification;

require_once __DIR__.'/../../structure/test/TriggerFixture.php';

/**
 * `NotificationLib::emit()` n'avale que ce qui laisse le geste valable.
 *
 * Un interblocage défait côté MySQL toute la transaction du geste : avalé, il laissait l'appelant
 * buter sur sa requête suivante (« Transaction rolled back by MySQL »), sans la cause que ses
 * reprises savent lire. Un autre échec de la mise en file ne défait rien, et le geste continue.
 *
 * Les échecs sont joués par un déclencheur posé sur la file pour deux seules références du test,
 * créé avant la transaction de la première méthode, puisque sa création valide toute transaction
 * ouverte, et retiré à la fin du fichier. Un interblocage simulé lève le code 1213 que
 * `Database::handleFailure()` traduit, comme `selling/test/MarketDeviceAtomic.t.php`.
 *
 * Lancement : dev/test package=notification file=NotificationEmitLostTransaction
 */
class NotificationEmitLostTransactionTest extends \dev\TransactionTest {

	use \structure\TriggerFixture;

	const TRIGGER = 'zzNotificationEmitLostTransaction';

	const REFERENCE_DEADLOCK = 999999001;
	const REFERENCE_FAILURE = 999999002;

	private \structure\Structure $eStructure;

	private \Closure $enabledInitial;
	private \Closure $pilotageInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new \queue\TaskModel();
	}

	public function init(): void {

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(\structure\FixtureLib::F1)
			->get();

		$this->enabledInitial = NotificationSetting::$enabled;
		$this->pilotageInitial = NotificationSetting::$pilotage;

		$action = \queue\Task::model()->pdo()->quote(NotificationLib::getAction(\shop\NotificationLib::SALE));

		$this->createTrigger(\queue\Task::model(), self::TRIGGER, 'INSERT',
			'BEGIN '.
				'IF NEW.action = '.$action.' AND NEW.element = '.self::REFERENCE_DEADLOCK.' THEN '.
					"SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = '".self::TRIGGER."'; ".
				'END IF; '.
				'IF NEW.action = '.$action.' AND NEW.element = '.self::REFERENCE_FAILURE.' THEN '.
					"SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::TRIGGER."'; ".
				'END IF; '.
			'END'
		);

	}

	public function setUp(): void {

		parent::setUp();

		NotificationSetting::$enabled = fn(\structure\Structure $eStructure): bool => TRUE;
		NotificationSetting::$pilotage = fn(\structure\Structure $eStructure): bool => TRUE;

	}

	public function finalize(): void {

		NotificationSetting::$enabled = $this->enabledInitial;
		NotificationSetting::$pilotage = $this->pilotageInitial;

		$this->dropTrigger(\queue\Task::model(), self::TRIGGER);

	}

	public function testDeadlockLeavesTheGesture(): void {

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure #'.\structure\FixtureLib::F1.' du décor, semée par structure/configure/fixtureAi write=1') === FALSE) {
			return;
		}

		$caught = NULL;

		try {
			NotificationLib::emit($this->eStructure, \shop\NotificationLib::SALE, self::REFERENCE_DEADLOCK);
		} catch(\Throwable $e) {
			$caught = $e;
		}

		// L'interblocage est voulu : la transaction qu'il a défaite se renouvelle, sans quoi le lanceur rejouerait la méthode
		$this->recoverFromDeadlock();

		$this->assertTrue($caught instanceof \DeadLockException, 'l\'interblocage remonte au geste, au lieu de '.($caught === NULL ? 'rien' : get_class($caught)));

	}

	public function testOtherFailureKeepsTheGesture(): void {

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure #'.\structure\FixtureLib::F1.' du décor, semée par structure/configure/fixtureAi write=1') === FALSE) {
			return;
		}

		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		}, E_USER_WARNING);

		try {
			NotificationLib::emit($this->eStructure, \shop\NotificationLib::SALE, self::REFERENCE_FAILURE);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals(1, count($warnings), 'l\'échec de la mise en file est signalé');
		$this->assertTrue(\queue\Task::model()->inTransaction(), 'la transaction du geste reste ouverte');

		$this->assertEquals(0, \queue\Task::model()
			->whereReference($this->eStructure['id'])
			->whereElement(self::REFERENCE_FAILURE)
			->count(), 'le geste lit encore la base, sans tâche écrite');

	}

}
?>
