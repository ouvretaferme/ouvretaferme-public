<?php
namespace hr;

/**
 * Le chevauchement d'une période se juge dans `build()`, hors de toute transaction, puis se rejuge sous le verrou
 * des périodes de la personne au moment d'écrire (`PresenceLib::create()` et `update()`) : deux gestes simultanés sur
 * la même personne ne posent plus deux périodes qui se chevauchent.
 *
 * La course elle-même ne se joue pas dans un test, qui n'a qu'une connexion. Ce qui s'y prouve, c'est le second
 * jugement : l'état que `build()` aurait laissé passer, parce que l'autre geste n'était pas encore écrit, est posé
 * avant l'appel, et l'écriture le refuse.
 * 1. une période qui chevauche une période écrite depuis `build()` est refusée, et rien ne s'écrit ;
 * 2. un départ repoussé sur la période suivante est refusé, et le départ enregistré reste ;
 * 3. un départ qui ne touche aucune autre période s'enregistre ;
 * 4. une période pour une personne sortie de l'équipe depuis `build()` est refusée, et rien ne s'écrit.
 *
 * Décor : F1, une personne sans compte créée dans la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=hr file=PresenceLock
 */
class PresenceLockTest extends \dev\TransactionTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	private \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		if($this->eStructure->notEmpty()) {
			\structure\StructureLib::connectDatabase($this->eStructure, migrate: FALSE);
		}

	}

	protected function getTransactionModel(): \ModuleModel {
		return new PresenceModel();
	}

	public function testOverlapWrittenSinceBuildIsRefused(): void {

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure #'.self::STRUCTURE.' existe') === FALSE) {
			return;
		}

		[$eTeammate] = $this->createTeammate('2002-04-01', '2002-09-30');

		$fw = new \FailWatch();

		PresenceLib::create($this->newPresence($eTeammate['user'], '2002-06-01', '2002-12-31'));

		$this->assertTrue($fw->has('Presence::to.present'), 'la période qui chevauche est refusée, lu : '.json_encode($fw->get()));
		$this->assertEquals(1, $this->countPresences($eTeammate['user']), 'aucune période ne s\'ajoute');

	}

	public function testDepartureOntoTheNextPresenceIsRefused(): void {

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure #'.self::STRUCTURE.' existe') === FALSE) {
			return;
		}

		[$eTeammate, $ePresenceFirst] = $this->createTeammate('2002-04-01', '2002-06-30');

		PresenceLib::create($this->newPresence($eTeammate['user'], '2002-09-01', '2002-12-31'));

		$fw = new \FailWatch();

		$ePresenceFirst['to'] = '2002-10-31';
		PresenceLib::update($ePresenceFirst, ['to']);

		$this->assertTrue($fw->has('Presence::to.present'), 'le départ repoussé sur la période suivante est refusé, lu : '.json_encode($fw->get()));
		$this->assertEquals('2002-06-30', $this->readTo($ePresenceFirst), 'le départ enregistré reste');

	}

	public function testDepartureClearOfOtherPresencesIsWritten(): void {

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure #'.self::STRUCTURE.' existe') === FALSE) {
			return;
		}

		[$eTeammate, $ePresenceFirst] = $this->createTeammate('2002-04-01', '2002-06-30');

		PresenceLib::create($this->newPresence($eTeammate['user'], '2002-09-01', '2002-12-31'));

		$fw = new \FailWatch();

		$ePresenceFirst['to'] = '2002-07-31';
		PresenceLib::update($ePresenceFirst, ['to']);

		$this->assertTrue($fw->ok(), 'le départ s\'enregistre, lu : '.json_encode($fw->get()));
		$this->assertEquals('2002-07-31', $this->readTo($ePresenceFirst), 'le nouveau départ est écrit');

	}

	public function testPresenceAfterLeavingTheTeamIsRefused(): void {

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure #'.self::STRUCTURE.' existe') === FALSE) {
			return;
		}

		[$eTeammate] = $this->createTeammate('2002-04-01', '2002-06-30');

		TeammateLib::delete($eTeammate);

		$fw = new \FailWatch();

		PresenceLib::create($this->newPresence($eTeammate['user'], '2002-09-01', '2002-12-31'));

		$this->assertTrue($fw->has('Presence::user.teammate'), 'la période sans fiche d\'équipe est refusée, lu : '.json_encode($fw->get()));
		$this->assertEquals(0, $this->countPresences($eTeammate['user']), 'aucune période ne s\'écrit');

	}

	/**
	 * @return array{0: Teammate, 1: Presence}
	 */
	private function createTeammate(string $from, ?string $to): array {

		$eUser = new \user\User([
			'firstName' => 'Période',
			'lastName' => 'Verrou',
			'email' => 'zz-presence-lock-'.uniqid().'@example.org',
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => FALSE,
			'roleProducer' => TRUE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Rattaché comme une personne sans compte : `TeammateLib::create()` refuse une fiche d'équipe à qui n'est pas membre.
		\structure\MemberLib::createGhostUser($this->eStructure, $eUser);

		$ePresence = new Presence([
			'from' => $from,
			'to' => $to
		]);

		$eTeammate = new Teammate([
			'structure' => $this->eStructure,
			'user' => $eUser,
			'ePresence' => $ePresence
		]);

		TeammateLib::create($eTeammate);

		return [$eTeammate, $ePresence];

	}

	/**
	 * Posée hors `build()`, qui l'aurait refusée : c'est l'état que `build()` a laissé passer avant que l'autre geste
	 * s'écrive.
	 */
	private function newPresence(\user\User $eUser, string $from, ?string $to): Presence {

		return new Presence([
			'structure' => $this->eStructure,
			'user' => $eUser,
			'from' => $from,
			'to' => $to
		]);

	}

	private function countPresences(\user\User $eUser): int {

		return Presence::model()
			->whereStructure($this->eStructure)
			->whereUser($eUser)
			->count();

	}

	private function readTo(Presence $ePresence): ?string {

		return Presence::model()
			->select('to')
			->whereId($ePresence)
			->get()['to'];

	}

}
?>
