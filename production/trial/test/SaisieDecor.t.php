<?php
namespace trial;

/**
 * Base des tests de la saisie : le décor des essais (`TrialDecorTest`), plus un essai lancé avec ses
 * participants, monté par les Lib comme l'équipe le monte à l'écran.
 *
 * Abstraite, donc ignorée par TestLib::run().
 */
abstract class SaisieDecorTest extends TrialDecorTest {

	protected int $hashes = 0;

	/**
	 * Une invitation et une relance s'enregistrent sans que le fournisseur d'e-mails soit appelé : le refus que
	 * l'envoi signale alors est tu, et lui seul. Le reste va au gestionnaire du lanceur, que PHP n'appelle pas de
	 * lui-même et qui compte les avertissements.
	 */
	public function setUp(): void {

		parent::setUp();

		\util\CurlLib::setLocked(TRUE);

		$previous = NULL;
		$previous = set_error_handler(function(int $code, string $message, ...$context) use(&$previous): bool {

			if(str_contains($message, 'HTTP requests are locked')) {
				return TRUE;
			}

			return ($previous === NULL) ? FALSE : (bool)$previous($code, $message, ...$context);

		});

	}

	public function tearDown(): void {

		restore_error_handler();
		\util\CurlLib::setLocked(FALSE);

		parent::tearDown();

	}

	/**
	 * Un fichier tel que `/media/:put` l'enregistre pour le compte connecté. Écrit sans build() : le
	 * dépôt d'un fichier n'a pas de formulaire, l'envoi pose la ligne lui-même (`MediaLib::send()`).
	 */
	protected function createMedia(): string {

		$hash = str_pad('trialtest'.(++$this->hashes), 19, 'x').'j';

		$eMedia = new \media\Media([
			'user' => \user\ConnectionLib::getOnline(),
			'type' => 'trial-photo',
			'hash' => $hash,
			'status' => \media\Media::ACTIVE,
		]);

		\media\Media::model()->insert($eMedia);

		return $hash;

	}

	protected function createPhoto(Participant $eParticipant, Variety $eVariety, Criterion $eCriterion, string $hash): \FailWatch {

		$fw = new \FailWatch();

		$ePhoto = new Photo([
			'participant' => $eParticipant,
			'variety' => $eVariety,
			'criterion' => $eCriterion,
		]);

		$ePhoto->build(PhotoLib::getPropertiesCreate(), ['hash' => $hash, 'takenAt' => \Clock::date()], new \PropertyList('create'));

		if($fw->ok()) {
			PhotoLib::create($ePhoto);
		}

		return $fw;

	}

	protected function invite(Trial $eTrial, array $users): \FailWatch {

		$fw = new \FailWatch();

		ParticipantLib::createCollection(TrialLib::getById($eTrial['id']), array_map(fn(\user\User $eUser) => $eUser['id'], $users));

		return $fw;

	}

	/**
	 * Un essai de deux variétés, ouvert à la remarque sur la note globale, auquel participent le
	 * membre et l'équipe, puis lancé.
	 */
	protected function createOpenTrial(array $criteria = [], bool $anonymous = FALSE): Trial {

		$eTrial = $this->createTrial();

		if($anonymous) {
			$eTrial->build(['anonymous'], ['anonymous' => 1]);
			TrialLib::update($eTrial, ['anonymous']);
		}

		$this->createVariety($eTrial, 'Variété A');
		$this->createVariety($eTrial, 'Variété B');

		foreach($criteria as [$input, $choices]) {
			$fw = $this->createCriterion($eTrial, $input, $choices);
			$this->assertTrue($fw->ok(), 'critère '.$input['name'].' créé, lu : '.json_encode($fw->get()));
		}

		$this->assertTrue($this->invite($eTrial, [$this->eUserMember, $this->eUserStaff])->ok(), 'participants invités');

		$fw = new \FailWatch();
		TrialLib::start(TrialLib::getById($eTrial['id']));
		$this->assertTrue($fw->ok(), 'essai démarré, lu : '.json_encode($fw->get()));

		return TrialLib::getById($eTrial['id']);

	}

	protected function getParticipant(Trial $eTrial, \user\User $eUser): Participant {
		return ParticipantLib::getByTrialAndUser($eTrial, $eUser);
	}

	/** La participation d'un compte qui vient de commencer sa saisie : rien ne s'y écrit avant. */
	protected function getParticipantStarted(Trial $eTrial, \user\User $eUser): Participant {

		ParticipantLib::start($this->getParticipant($eTrial, $eUser));

		return $this->getParticipant($eTrial, $eUser);

	}

	protected function getVariety(Trial $eTrial, string $name): Variety {
		return VarietyLib::getByTrial($eTrial)->find(fn(Variety $eVariety) => $eVariety['name'] === $name)->first();
	}

	protected function getCriterion(Trial $eTrial, string $name): Criterion {
		return CriterionLib::getByTrial($eTrial)->find(fn(Criterion $eCriterion) => $eCriterion['name'] === $name)->first();
	}

	protected function getOverall(Trial $eTrial): Criterion {
		return CriterionLib::getByTrial($eTrial)->find(fn(Criterion $eCriterion) => $eCriterion['overall'])->first();
	}

	/**
	 * Comme `value:doSave` : les cases postées d'une variété, construites puis écrites.
	 */
	protected function save(Participant $eParticipant, Variety $eVariety, \Collection $cCriterion, array $input, bool $corrected = FALSE): \FailWatch {

		$fw = new \FailWatch();

		$values = ValueLib::buildForVariety($eParticipant, $eVariety, $cCriterion, $input);

		if($fw->ok()) {
			ValueLib::saveForVariety($eParticipant, $eVariety, $values, $corrected);
		}

		return $fw;

	}

	protected function getValue(Participant $eParticipant, Variety $eVariety, Criterion $eCriterion): Value {

		$ccValue = ValueLib::getByParticipant($eParticipant);

		return ($ccValue->offsetExists($eVariety['id']) and $ccValue[$eVariety['id']]->offsetExists($eCriterion['id'])) ?
			$ccValue[$eVariety['id']][$eCriterion['id']] :
			new Value();

	}

}
?>
