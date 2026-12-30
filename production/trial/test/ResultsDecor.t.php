<?php
namespace trial;

/**
 * Base des tests des résultats d'un essai : le décor de la saisie (`SaisieDecorTest`), plus cinq comptes sans autre
 * ferme que celles que le cas leur donne, et de quoi leur faire remplir un essai. Le seuil des résultats compte des
 * fermes, il s'éprouve donc sur des comptes dont le test connait toutes les adhésions.
 *
 * Abstraite, donc ignorée par TestLib::run().
 */
abstract class ResultsDecorTest extends SaisieDecorTest {

	/** @var \user\User[] des comptes membres du groupe A et d'aucune ferme */
	protected array $users = [];

	public function setUp(): void {

		parent::setUp();

		// Aucune adhésion : les fermes que le cas leur donne sont les seules, et celles d'un vrai compte de la copie
		// ne servent jamais d'attendu.
		$cUser = \user\User::model()
			->select(\user\User::getSelection())
			->join(\structure\Member::model(), 'm1.id = m2.user', 'LEFT')
			->where('m2.id IS NULL')
			->where('m1.status', \user\User::ACTIVE)
			->where('m1.id', 'NOT IN', [$this->eUserStaff['id'], $this->eUserMember['id'], $this->eUserOther['id'], $this->eUserOutside['id']])
			->sort(['m1.id' => SORT_ASC])
			->getCollection(0, 5);

		$this->assertDecorPresent($cUser->count() === 5, 'cinq comptes sans aucune adhésion');

		foreach($cUser as $eUser) {
			$this->join($eUser, $this->eStructureA);
			$this->users[] = $eUser;
		}

		$this->setUser($this->eUserStaff);

	}

	/**
	 * Une adhésion se pose comme dans `TrialDecorTest`, sans build() : un rôle et un statut ne se saisissent pas.
	 */
	protected function join(\user\User $eUser, \structure\Structure $eStructure): void {

		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $eStructure,
			'role' => \structure\RoleLib::getOne($eStructure, 'member'),
			'status' => \structure\Member::IN,
		]));

	}

	/**
	 * Rattache des comptes à des fermes du décor : `$farms[$position]` liste les fermes du compte de cette position.
	 */
	protected function giveFarms(array $farms): void {

		foreach($farms as $position => $structures) {
			foreach($structures as $structure) {
				$this->join($this->users[$position], \structure\StructureLib::getById($structure));
			}
		}

	}

	/**
	 * Un essai en cours, de deux variétés par défaut, auquel participent les `$number` premiers comptes, saisie commencée.
	 */
	protected function openTrial(int $number, array $criteria = [], array $varieties = ['Variété A', 'Variété B']): Trial {

		$eTrial = $this->createTrial();

		foreach($varieties as $variety) {
			$this->createVariety($eTrial, $variety);
		}

		foreach($criteria as [$input, $choices]) {
			$fw = $this->createCriterion($eTrial, $input, $choices);
			$this->assertTrue($fw->ok(), 'critère '.$input['name'].' créé, lu : '.json_encode($fw->get()));
		}

		$this->assertTrue($this->invite($eTrial, array_slice($this->users, 0, $number))->ok(), 'participants invités');

		TrialLib::start(TrialLib::getById($eTrial['id']));

		foreach(array_slice($this->users, 0, $number) as $eUser) {
			ParticipantLib::start($this->getParticipant($eTrial, $eUser));
		}

		return TrialLib::getById($eTrial['id']);

	}

	/**
	 * Les réponses d'une case, `$inputs[$position]` étant la saisie du compte de cette position.
	 */
	protected function answer(Trial $eTrial, string $variety, string $criterion, array $inputs): void {

		$eVariety = $this->getVariety($eTrial, $variety);
		$eCriterion = $this->readCriterion($eTrial, $criterion);

		foreach($inputs as $position => $input) {

			$values = [];

			foreach($input as $property => $value) {
				$values[$property] = [Value::getIndex($eVariety, $eCriterion) => $value];
			}

			$this->setUser($this->users[$position]);
			$fw = $this->save($this->getParticipant($eTrial, $this->users[$position]), $eVariety, new \Collection([$eCriterion['id'] => $eCriterion]), $values);
			$this->setUser($this->eUserStaff);

			$this->assertTrue($fw->ok(), $criterion.' saisi par le compte '.$position.', lu : '.json_encode($fw->get()));

		}

	}

	protected function readCriterion(Trial $eTrial, string $name): Criterion {
		return ($name === 'overall') ? $this->getOverall($eTrial) : $this->getCriterion($eTrial, $name);
	}

	protected function close(Trial $eTrial): void {

		$fw = new \FailWatch();
		TrialLib::close(TrialLib::getById($eTrial['id']));
		$this->assertTrue($fw->ok(), 'essai clôturé, lu : '.json_encode($fw->get()));

	}

}
?>
