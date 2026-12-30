<?php
namespace trial;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les cases d'une saisie : ce que chaque type de critère accepte et refuse, les bornes d'une case
 * (essai, état, variété non cultivée), la correction de l'équipe et le retrait d'un critère en cours.
 *
 * Lancement : dev/test package=trial file=Value
 */
class ValueTest extends SaisieDecorTest {

	use \structure\PageReplayFixture;

	private Trial $eTrial;
	private Participant $eParticipant;
	private Variety $eVariety;
	private \Collection $cCriterion;

	public function setUp(): void {

		parent::setUp();

		$this->eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g', 'hasNote' => 1], []],
			[['type' => Criterion::YIELD, 'name' => 'Rendement mesuré', 'yieldBasis' => Criterion::PLANT], []],
			[['type' => Criterion::DATE, 'name' => 'Première récolte'], []],
			[['type' => Criterion::CHOICE_SINGLE, 'name' => 'Forme'], ['name' => ['Ronde', 'Allongée']]],
			[['type' => Criterion::CHOICE_MULTIPLE, 'name' => 'Défauts'], ['name' => ['Fente', 'Collet vert']]],
			[['type' => Criterion::BOOLEAN, 'name' => 'Résistance'], []],
			[['type' => Criterion::TEXT, 'name' => 'Observations'], []],
			[['type' => Criterion::SYMPTOM, 'name' => 'Tavelure'], []],
		]);

		$this->setUser($this->eUserMember);

		$this->eParticipant = $this->getParticipant($this->eTrial, $this->eUserMember);
		ParticipantLib::start($this->eParticipant);
		$this->eParticipant = $this->getParticipant($this->eTrial, $this->eUserMember);

		$this->eVariety = $this->getVariety($this->eTrial, 'Variété A');
		$this->cCriterion = CriterionLib::getByTrial($this->eTrial);

	}

	/**
	 * Une ferme invitée qui n'a pas commencé : chaque envoi forgé est refusé et n'écrit rien, le même envoi passe une fois
	 * la saisie commencée, et l'équipe corrige avant comme après.
	 */
	public function testNothingBeforeTheStart(): void {

		$eTrial = $this->createOpenTrial([
			[['type' => Criterion::NUMBER, 'name' => 'Poids moyen', 'unit' => 'g', 'hasPhotos' => 1], []],
		]);

		$eParticipant = $this->getParticipant($eTrial, $this->eUserMember);
		$eVariety = $this->getVariety($eTrial, 'Variété A');
		$eCriterion = $this->getCriterion($eTrial, 'Poids moyen');

		$count = fn(): array => [
			Value::model()->whereParticipant($eParticipant)->count(),
			Photo::model()->whereParticipant($eParticipant)->count(),
			ParticipantVariety::model()->whereParticipant($eParticipant)->count(),
		];

		$play = function(string $page, string $name, \user\User $eUser, array $input): \Throwable {
			\structure\MemberLib::clearCache();
			return $this->replayPage($page, $name, 'POST', $eUser, $input);
		};

		$getValue = fn(string $number): array => [
			'participant' => (string)$eParticipant['id'],
			'variety' => (string)$eVariety['id'],
			'criteria' => [(string)$eCriterion['id']],
			'number' => [Value::getIndex($eVariety, $eCriterion) => $number],
		];

		$this->setUser($this->eUserMember);

		$photo = [
			'participant' => (string)$eParticipant['id'],
			'variety' => (string)$eVariety['id'],
			'criterion' => (string)$eCriterion['id'],
			'hash' => $this->createMedia(),
			'takenAt' => \Clock::date(),
		];

		$notGrown = ['id' => (string)$eParticipant['id'], 'variety' => (string)$this->getVariety($eTrial, 'Variété B')['id'], 'notGrown' => '1'];

		$thrown = $play('trial/value', 'doSave', $this->eUserMember, $getValue('12'));
		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Value::trial.closed'), 'la valeur est refusée, lu : '.$this->describeThrown($thrown));

		$thrown = $play('trial/photo', 'doCreate', $this->eUserMember, $photo);
		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Photo::trial.closed'), 'la photo aussi, lu : '.$this->describeThrown($thrown));

		$thrown = $play('trial/participant', 'doUpdateNotGrown', $this->eUserMember, $notGrown);
		$this->assertTrue($thrown instanceof \NotExpectedAction, '« non cultivée » aussi, lu : '.$this->describeThrown($thrown));

		$this->assertEquals([0, 0, 0], $count(), 'rien n\'est écrit');

		$thrown = $play('trial/value', 'doCorrect', $this->eUserStaff, $getValue('10'));
		$this->assertTrue($thrown instanceof \ViewAction, 'l\'équipe corrige une ferme qui n\'a pas commencé, lu : '.$this->describeThrown($thrown));
		$this->assertEquals(10.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number']);

		$this->setUser($this->eUserMember);
		$eParticipant = $this->getParticipantStarted($eTrial, $this->eUserMember);
		$this->assertEquals(10.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number'], 'la ferme qui commence retrouve la valeur de l\'équipe');

		$thrown = $play('trial/value', 'doSave', $this->eUserMember, $getValue('12'));
		$this->assertTrue($thrown instanceof \ViewAction, 'la même valeur passe une fois commencé, lu : '.$this->describeThrown($thrown));

		$thrown = $play('trial/photo', 'doCreate', $this->eUserMember, $photo);
		$this->assertTrue($thrown instanceof \ViewAction, 'la même photo aussi, lu : '.$this->describeThrown($thrown));

		$thrown = $play('trial/participant', 'doUpdateNotGrown', $this->eUserMember, $notGrown);
		$this->assertTrue($thrown instanceof \ReloadAction, '« non cultivée » aussi, lu : '.$this->describeThrown($thrown));

		$this->assertEquals([1, 1, 1], $count(), 'et chacune s\'écrit');
		$this->assertEquals(12.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number']);

		$thrown = $play('trial/value', 'doCorrect', $this->eUserStaff, $getValue('14'));
		$this->assertTrue($thrown instanceof \ViewAction, 'l\'équipe corrige encore, lu : '.$this->describeThrown($thrown));
		$this->assertEquals(14.0, (float)$this->getValue($eParticipant, $eVariety, $eCriterion)['number']);

	}

	/** Un essai clos puis rouvert : la ferme qui avait commencé écrit toujours, sans recommencer. */
	public function testStartedKeepsWritingAfterReopening(): void {

		TrialLib::close(TrialLib::getById($this->eTrial['id']));
		$this->assertTrue($this->saveOne('overall', ['rating' => 3])->has('Value::trial.closed'), 'clôturé, il refuse la saisie');

		TrialLib::reopen(TrialLib::getById($this->eTrial['id']));
		$this->eParticipant = $this->getParticipant($this->eTrial, $this->eUserMember);

		$this->assertTrue($this->eParticipant->assertWrite(), 'rouvert, la saisie se rouvre');
		$this->assertTrue($this->saveOne('overall', ['rating' => 4])->ok());
		$this->assertEquals(4, $this->value('overall')['rating'], 'et la valeur s\'écrit');

	}

	private function criterion(string $name): Criterion {
		return $name === 'overall' ? $this->getOverall($this->eTrial) : $this->getCriterion($this->eTrial, $name);
	}

	private function saveOne(string $name, array $input, bool $corrected = FALSE): \FailWatch {

		$eCriterion = $this->criterion($name);

		$values = [];
		foreach($input as $property => $value) {
			$values[$property] = [Value::getIndex($this->eVariety, $eCriterion) => $value];
		}

		return $this->save($this->eParticipant, $this->eVariety, new \Collection([$eCriterion['id'] => $eCriterion]), $values, $corrected);

	}

	private function value(string $name): Value {
		return $this->getValue($this->eParticipant, $this->eVariety, $this->criterion($name));
	}

	public function testTypes(): void {

		$this->assertTrue($this->saveOne('overall', ['rating' => 6])->has('Value::rating.check'), 'une note de 6 est refusée');
		$this->assertTrue($this->saveOne('overall', ['rating' => 5])->ok(), 'une note de 5 est acceptée');
		$this->assertEquals(5, $this->value('overall')['rating']);

		$this->assertTrue($this->saveOne('Poids moyen', ['number' => '-12,5', 'note' => 'Petits fruits'])->ok(), 'un nombre négatif est accepté');
		$this->assertEquals(-12.5, (float)$this->value('Poids moyen')['number']);
		$this->assertEquals('Petits fruits', $this->value('Poids moyen')['note'], 'la remarque se pose sur un critère qui l\'accepte');

		$this->assertTrue($this->saveOne('Première récolte', ['date' => '2026-07-14', 'note' => 'Hors champ'])->ok());
		$this->assertEquals(NULL, $this->value('Première récolte')['note'], 'pas de remarque sur un critère qui ne l\'accepte pas');

		$this->assertTrue($this->saveOne('Rendement mesuré', ['weight' => '12', 'quantity' => '2.5'])->has('Value::quantity.plants'), 'un nombre de plants est entier');
		$this->assertTrue($this->saveOne('Rendement mesuré', ['weight' => '12', 'quantity' => '4'])->ok());
		$this->assertEquals(3.0, $this->value('Rendement mesuré')->getYield(), 'le rendement par plant se calcule');

		$this->assertTrue($this->saveOne('Résistance', ['boolean' => ''])->ok(), 'oui / non se laisse vide');
		$this->assertTrue($this->value('Résistance')->empty(), 'une case vide ne s\'écrit pas');

		$this->assertTrue($this->saveOne('Observations', ['text' => str_repeat('a', 1001)])->has('Value::text.check'), 'un texte de 1 001 caractères est refusé');

	}

	/**
	 * Un nombre trop grand et un nombre trop précis sont refusés chacun pour sa raison, pour chacune des trois valeurs
	 * chiffrées, et la borne elle-même s'enregistre. Aucun refus n'écrit la borne de la colonne.
	 */
	public function testNumberBounds(): void {

		$cases = [
			'number' => ['Poids moyen', [], '999999999.999', '1000000000', '1.2345', 3],
			'weight' => ['Rendement mesuré', ['quantity' => '4'], '99999999.99', '100000000', '1.234', 2],
			'quantity' => ['Rendement mesuré', ['weight' => '4'], '99999999', '100000000', '1.234', 2],
		];

		foreach($cases as $property => [$criterion, $input, $highest, $over, $precise, $decimal]) {

			$this->assertTrue($this->saveOne($criterion, $input + [$property => $highest])->ok(), $property.' : la borne s\'enregistre');
			$this->assertEquals((float)$highest, (float)$this->value($criterion)[$property], $property.' : telle quelle');

			foreach(['trop grande' => [$over, 'max'], 'trop précise' => [$precise, 'check']] as $case => [$value, $step]) {

				$this->assertTrue($this->saveOne($criterion, $input + [$property => $value])->has('Value::'.$property.'.'.$step), $property.' : une valeur '.$case.' est refusée');
				$this->assertEquals((float)$highest, (float)$this->value($criterion)[$property], $property.' : et l\'ancienne reste, '.$case);

			}

			$this->assertTrue(str_contains(AlertUi::getError('Value::'.$property.'.check', []), $decimal.' décimales'), $property.' : le refus dit sa précision');
			$this->assertEquals(0, preg_match('/\d{3}/', AlertUi::getError('Value::'.$property.'.check', [])), $property.' : et jamais la borne de la colonne');
			$this->assertTrue(AlertUi::getError('Value::'.$property.'.max', []) !== NULL, $property.' : une valeur trop grande a sa phrase');

		}

	}

	// Une note de symptômes se range comme une note, de 1 à 5.
	public function testSymptom(): void {

		$this->assertTrue($this->saveOne('Tavelure', ['rating' => 0])->has('Value::rating.check'), 'une note de symptômes de 0 est refusée');
		$this->assertTrue($this->saveOne('Tavelure', ['rating' => 6])->has('Value::rating.check'), 'une note de symptômes de 6 est refusée');
		$this->assertTrue($this->saveOne('Tavelure', ['rating' => 1, 'number' => 12])->ok(), 'une note de 1, aucun symptôme, est acceptée');

		$eValue = $this->value('Tavelure');
		$this->assertEquals(1, $eValue['rating']);
		$this->assertEquals(NULL, $eValue['number'], 'seule la note s\'écrit');

	}

	public function testChoices(): void {

		$eCriterionShape = $this->criterion('Forme');
		$eCriterionDefect = $this->criterion('Défauts');

		$shapes = $eCriterionShape['cCriterionChoice']->getIds();
		$defects = $eCriterionDefect['cCriterionChoice']->getIds();

		$this->assertTrue($this->saveOne('Forme', ['choices' => $shapes])->has('Value::choices.single'), 'deux choix sur une réponse unique sont refusés');
		$this->assertTrue($this->saveOne('Défauts', ['choices' => $defects])->ok(), 'plusieurs choix sur plusieurs réponses');
		$this->assertEquals(2, $this->value('Défauts')['cValueChoice']->count());

		try {
			$this->saveOne('Forme', ['choices' => [$defects[0]]]);
			$this->assertTrue(FALSE, 'un choix d\'un autre critère est refusé');
		} catch(\NotExpectedAction) {
			$this->assertTrue(TRUE, 'un choix d\'un autre critère est refusé');
		}

	}

	public function testBounds(): void {

		$eTrialOther = $this->createOpenTrial();
		$eVarietyOther = $this->getVariety($eTrialOther, 'Variété A');
		$eCriterion = $this->criterion('overall');

		$fw = $this->save($this->eParticipant, $eVarietyOther, new \Collection([$eCriterion['id'] => $eCriterion]), ['rating' => [Value::getIndex($eVarietyOther, $eCriterion) => 3]]);
		$this->assertTrue($fw->has('Value::variety.trial'), 'une variété d\'un autre essai est refusée');

		// Chaque carte de la saisie poste sous l'index de sa variété : la note d'une autre carte ne se lit pas.
		$eVarietyB = $this->getVariety($this->eTrial, 'Variété B');
		$this->assertTrue($this->save($this->eParticipant, $this->eVariety, new \Collection([$eCriterion['id'] => $eCriterion]), ['rating' => [Value::getIndex($eVarietyB, $eCriterion) => 2]])->ok());
		$this->assertTrue($this->value('overall')->empty(), 'une note postée sous l\'index d\'une autre variété ne s\'écrit pas');

		$this->assertTrue($this->eParticipant->assertWrite(), 'l\'essai en cours s\'écrit');

		$eParticipantDraft = new Participant($this->eParticipant->getArrayCopy());
		$eParticipantDraft['trial'] = clone $this->eParticipant['trial'];
		$eParticipantDraft['trial']['status'] = Trial::DRAFT;
		$this->assertFalse($eParticipantDraft->acceptWrite(), 'pas de saisie en préparation');
		$eParticipantDraft['trial']['status'] = Trial::CLOSED;
		$this->assertFalse($eParticipantDraft->acceptWrite(), 'pas de saisie sur un essai clôturé');

	}

	public function testCorrection(): void {

		$this->saveOne('overall', ['rating' => 2]);

		$this->setUser($this->eUserStaff);
		$this->assertTrue($this->eParticipant->assertCorrect(), 'l\'équipe corrige');
		$this->assertTrue($this->saveOne('overall', ['rating' => 3], corrected: TRUE)->ok());
		$this->assertTrue($this->value('overall')->isCorrected(), 'la correction pose sa mention');

		$this->setUser($this->eUserMember);
		$this->saveOne('overall', ['rating' => 4]);
		$this->assertFalse($this->value('overall')->isCorrected(), 'le participant qui réécrit efface la mention');

	}

	public function testNotGrown(): void {

		$this->saveOne('overall', ['rating' => 4]);

		ParticipantVarietyLib::updateNotGrown($this->eParticipant, $this->eVariety, TRUE, FALSE);

		$this->assertEquals(0, Value::model()->whereParticipant($this->eParticipant)->whereVariety($this->eVariety)->count(), 'une variété non cultivée perd ses valeurs');

		$this->assertTrue($this->saveOne('overall', ['rating' => 5])->has('Value::variety.notGrown'), 'une variété non cultivée ne reçoit plus de valeur');
		$this->assertEquals(0, Value::model()->whereParticipant($this->eParticipant)->whereVariety($this->eVariety)->count(), 'le refus n\'écrit rien');

		$eCriterion = $this->criterion('overall');
		$values = [[new Value([
			'participant' => $this->eParticipant,
			'variety' => $this->eVariety,
			'criterion' => $eCriterion,
			'rating' => 5, 'number' => NULL, 'weight' => NULL, 'quantity' => NULL, 'date' => NULL, 'boolean' => NULL, 'text' => NULL, 'note' => NULL,
		]), new \Collection()]];

		// Construite avant la déclaration, comme une saisie partie juste avant elle : build() ne voit
		// donc pas la variété non cultivée, et c'est l'écriture qui doit la refuser.
		$fw = new \FailWatch();
		ValueLib::saveForVariety($this->eParticipant, $this->eVariety, $values, FALSE);
		$this->assertTrue($fw->has('Value::variety.notGrown'), 'l\'écriture relit la déclaration sous verrou');
		$this->assertEquals(0, Value::model()->whereParticipant($this->eParticipant)->whereVariety($this->eVariety)->count(), 'et n\'écrit rien');

		ParticipantVarietyLib::updateNotGrown($this->eParticipant, $this->eVariety, FALSE, FALSE);
		$this->assertTrue($this->saveOne('overall', ['rating' => 5])->ok(), 'cultivée de nouveau, elle reçoit des valeurs');

	}

	/**
	 * Retirer un critère d'un essai lancé rendait une erreur 500 alors que le retrait était écrit : le repeint
	 * de la table lit le décompte de valeurs de chaque roue, que seul l'onglet posait. Le geste passe ici par
	 * la route, comme le formulaire le poste.
	 */
	public function testDeleteRepaintsWithValueCounts(): void {

		$this->assertTrue($this->saveOne('overall', ['rating' => 4])->ok());

		$this->setUser($this->eUserStaff);

		$eCriterion = $this->criterion('Résistance');

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'POST');

		$_POST = ['id' => $eCriterion['id']];
		$_REQUEST = $_POST;

		$data = new \stdClass();

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'trial/criterion:doDelete'), $data);
			$action = NULL;
		} catch(\Throwable $e) {
			$action = $e;
		} finally {
			$_POST = [];
			$_REQUEST = [];
			$method->setValue(NULL, $methodBefore);
		}

		$this->assertTrue($action instanceof \ViewAction, 'le retrait rend la table repeinte');
		$this->assertEquals(0, Criterion::model()->whereId($eCriterion['id'])->count(), 'le critère est retiré');

		foreach($data->cCriterion as $eCriterionLeft) {
			$this->assertEquals($eCriterionLeft['overall'] ? 1 : 0, $eCriterionLeft['values'], 'chaque roue porte son décompte de valeurs');
		}

		new CriterionUi()->getList($data->eTrial, $data->cCriterion);

	}

	public function testDeleteCriterion(): void {

		$this->saveOne('Défauts', ['choices' => $this->criterion('Défauts')['cCriterionChoice']->getIds()]);

		$this->setUser($this->eUserStaff);

		$eCriterion = $this->criterion('Défauts');
		$this->assertTrue($eCriterion->assertDelete(), 'un critère se retire de l\'essai en cours');

		CriterionLib::delete($eCriterion);

		$this->assertEquals(0, Value::model()->whereCriterion($eCriterion)->count(), 'ses valeurs partent avec lui');
		$this->assertEquals(0, ValueChoice::model()->whereChoice('IN', $eCriterion['cCriterionChoice'])->count(), 'et leurs choix');

	}

}
?>
