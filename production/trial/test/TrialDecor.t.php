<?php
namespace trial;

/**
 * Base des tests du package : deux groupes aux essais allumés, et trois comptes posés dans la
 * transaction que chaque méthode annule.
 *
 * - `eUserStaff`, administrateur du groupe A ;
 * - `eUserMember`, membre du groupe A sans être de l'équipe ;
 * - `eUserOther`, administrateur du groupe B, et de rien dans le groupe A : c'est lui qui éprouve
 *   qu'un essai se borne à son groupe, ce que `PropertySentinel` ne voit pas sur `community` ;
 * - un compte sans aucune adhésion, `eUserOutside`.
 *
 * Les groupes sont pris parmi ceux de la base, et les comptes parmi ceux qui n'en sont pas membres :
 * créer un groupe crée sa base, une instruction DDL qui validerait la transaction du test.
 *
 * Abstraite, donc ignorée par TestLib::run().
 */
abstract class TrialDecorTest extends \dev\TransactionTest {

	protected \structure\Structure $eStructureA;
	protected \structure\Structure $eStructureB;

	protected \user\User $eUserStaff;
	protected \user\User $eUserMember;
	protected \user\User $eUserOther;
	protected \user\User $eUserOutside;

	protected \reference\Plant $ePlantTomato;
	protected \reference\Plant $ePlantZucchini;

	private \user\User $eUserInitial;

	protected function getTransactionModel(): \ModuleModel {
		return Trial::model();
	}

	public function init(): void {
		$this->eUserInitial = \user\ConnectionLib::getOnline();
	}

	public function setUp(): void {

		parent::setUp();

		$cStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereType(\structure\Structure::COMMUNITY)
			->whereCommunityType('IN', [\structure\Structure::PRODUCER, \structure\Structure::NETWORK])
			->whereStatus(\structure\Structure::ACTIVE)
			->sort(['id' => SORT_ASC])
			->getCollection(0, 2);

		$this->assertDecorPresent($cStructure->count() === 2, 'deux groupes de producteurs ou réseaux actifs');

		$structures = [new \structure\Structure(), new \structure\Structure()];

		foreach(array_keys($structures) as $position) {
			$structures[$position] = $cStructure->offsetExists($position) ? $cStructure[$position] : new \structure\Structure();
		}

		[$this->eStructureA, $this->eStructureB] = $structures;

		$cUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereId('NOT IN', \structure\Member::model()->select(['user'])->whereStructure('IN', $cStructure)->getColumn('user')->getIds(), if: $cStructure->notEmpty())
			->sort(['id' => SORT_ASC])
			->getCollection(0, 4);

		$this->assertDecorPresent($cUser->count() === 4, 'quatre comptes hors des deux groupes');

		[$this->eUserStaff, $this->eUserMember, $this->eUserOther, $this->eUserOutside] = array_map(fn(int $position) => $cUser[$position], range(0, 3));

		// Une adhésion se pose comme l'acceptation d'une invitation l'écrit (`InviteLib`), sans build() :
		// un rôle et un statut ne se saisissent pas.
		foreach([
			[$this->eUserStaff, $this->eStructureA, 'admin'],
			[$this->eUserMember, $this->eStructureA, 'member'],
			[$this->eUserOther, $this->eStructureB, 'admin'],
		] as [$eUser, $eStructure, $role]) {

			\structure\MemberLib::create(new \structure\Member([
				'user' => $eUser,
				'structure' => $eStructure,
				'role' => \structure\RoleLib::getOne($eStructure, $role),
				'status' => \structure\Member::IN,
			]));

		}

		foreach([$this->eStructureA, $this->eStructureB] as $eStructure) {
			\structure\FeatureLib::updateFeature($eStructure, 'hasCommunityTrial', TRUE);
		}

		$this->ePlantTomato = $this->getPlant('tomate');
		$this->ePlantZucchini = $this->getPlant('courgette');

		$this->assertDecorPresent($this->ePlantTomato->notEmpty() and $this->ePlantZucchini->notEmpty(), 'la tomate et la courgette au référentiel');

		$this->setUser($this->eUserStaff);

	}

	public function tearDown(): void {

		parent::tearDown();

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\MemberLib::clearCache();

	}

	protected function setUser(\user\User $eUser): void {

		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();

	}

	/**
	 * Un essai neuf du groupe A, relu avec ses deux nombres comme une page le lit.
	 */
	protected function createTrial(\reference\Plant $ePlant = new \reference\Plant(), array $input = []): Trial {

		if($ePlant->empty()) {
			$ePlant = $this->ePlantTomato;
		}

		$eTrial = new Trial([
			'community' => $this->eStructureA,
			'status' => Trial::DRAFT,
			'varieties' => 0,
			'criteria' => 0,
		]);

		$fw = new \FailWatch();

		$eTrial->build(TrialLib::getPropertiesCreate(), $input + [
			'plant' => $ePlant['id'],
			'season' => \Clock::year(),
			'name' => $ePlant['name'].' '.\Clock::year(),
			'reminder' => 0,
		], new \PropertyList('create'));

		TrialLib::create($eTrial);

		$this->assertTrue($fw->ok(), 'essai créé, lu : '.json_encode($fw->get()));

		return TrialLib::getById($eTrial['id']);

	}

	/**
	 * Comme la page : le nom se construit sur la ligne de l'essai, que le Lib rattache au référentiel.
	 */
	protected function createVariety(Trial $eTrial, string $name): \FailWatch {

		$fw = new \FailWatch();

		$eVariety = new Variety([
			'trial' => TrialLib::getById($eTrial['id']),
		]);

		$eVariety->build(VarietyLib::getPropertiesCreate(), ['name' => $name], new \PropertyList('create'));

		if($fw->ok()) {
			VarietyLib::create($eVariety);
		}

		return $fw;

	}

	protected function createCriterion(Trial $eTrial, array $input, array $choices = []): \FailWatch {

		$fw = new \FailWatch();

		$eCriterion = new Criterion([
			'trial' => TrialLib::getById($eTrial['id']),
			'overall' => FALSE,
			'reference' => new \reference\PlantCriterion(),
		]);
		$eCriterion->build(CriterionLib::getPropertiesCreate(), $input, new \PropertyList('create'));

		$cCriterionChoice = CriterionChoiceLib::buildForCriterion($eCriterion, $choices);

		if($fw->ok()) {
			CriterionLib::create($eCriterion, $cCriterionChoice);
		}

		return $fw;

	}

	/*
	 * La recherche du référentiel rend ce qu'une liste de choix affiche, et le décor éprouve les critères communs de
	 * l'espèce : il relit donc l'espèce trouvée avec ses critères.
	 */
	private function getPlant(string $name): \reference\Plant {

		$ePlant = \reference\PlantLib::search($name, 1)->first() ?? new \reference\Plant();

		if($ePlant->empty()) {
			return $ePlant;
		}

		return \reference\Plant::model()
			->select(['id', 'name', 'fqn', 'criteria'])
			->whereId($ePlant['id'])
			->get();

	}

}
?>
