<?php
namespace structure;

/**
 * Les rôles du décor gardent les droits que la création pose : `FixtureLib::check()` nomme chaque droit
 * écarté, `FixtureLib::apply()` le remet, et aucun des deux ne prend un rôle pour un autre.
 *
 * Le 2026-12-23, un test dont la transaction était déjà fermée a laissé `accounting` et `accountingProof`
 * changés sur le rôle de `decor.f1.planning@example.org` : le contrôle disait le décor en place, et cinq
 * échecs sont sortis sans rapport avec le code essayé.
 *
 * Hors de `Fixture`, dont l'`init()` monte le décor pour de bon : ici tout s'écrit dans la transaction du
 * cas. Chaque cas contrôle avant lui les structures qu'il lit, et des autres leur seule présence et leur
 * comptabilité. `apply()` parcourt tout le décor : ce qui l'arrête sur une autre structure fait échouer le cas.
 *
 * Lancement : dev/test package=structure file=FixtureRole
 */
class FixtureRoleTest extends \dev\TransactionTest {

	const EMAIL_PLANNING = 'decor.f1.planning@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return Role::model();
	}

	/**
	 * Les structures et leur comptabilité se contrôlent sur tout le décor : `apply()` crée celle qui manque,
	 * et son `CREATE DATABASE` ou ses `CREATE TABLE` valideraient la transaction du cas avec la dérive qu'il pose.
	 */
	private function assertInPlace(array $structures = [FixtureLib::F1]): bool {

		$count = Structure::model()
			->whereId('IN', StructureSetting::FIXTURE_STRUCTURES)
			->count();

		if($this->assertDecorPresent($count === count(StructureSetting::FIXTURE_STRUCTURES), 'toutes ses structures, structure/fixture write=1 crée celles qui manquent') === FALSE) {
			return FALSE;
		}

		$structuresAccounting = array_keys(array_filter(FixtureLib::DECOR, fn(array $decor) => $decor['financialYears'] !== []));

		$countAccounting = Feature::model()
			->whereStructure('IN', $structuresAccounting)
			->whereHasAccounting(TRUE)
			->count();

		if($this->assertDecorPresent($countAccounting === count($structuresAccounting), 'la comptabilité de chaque structure qui en déclare une, structure/fixture write=1 active celles qui manquent') === FALSE) {
			return FALSE;
		}

		$gaps = FixtureLib::check($structures);

		return $this->assertDecorPresent($gaps === [], 'les structures du cas en place avant lui, or '.implode(' · ', $gaps));

	}

	private function getRole(string $name): Role {

		return Role::model()
			->select(Role::getSelection())
			->whereStructure(FixtureLib::F1)
			->whereName($name)
			->get();

	}

	/**
	 * Les rôles de F1, colonne par colonne, et le rôle de chacun de ses membres : ce qu'`apply()` doit
	 * rendre tel quel.
	 */
	private function getState(): array {

		$state = [];

		$cRole = Role::model()
			->select(Role::getSelection())
			->whereStructure(FixtureLib::F1)
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($cRole as $eRole) {

			foreach(array_diff(Role::model()->getProperties(), ['structure']) as $property) {
				$state['rôle '.$eRole['id'].' '.$property] = var_export($eRole[$property], TRUE);
			}

		}

		$cMember = Member::model()
			->select(['id', 'role', 'user' => ['email']])
			->whereStructure(FixtureLib::F1)
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($cMember as $eMember) {
			$state[$eMember['user']['email']] = 'rôle '.$eMember['role']['id'];
		}

		return $state;

	}

	private function assertUnchanged(array $state, string $message): void {

		$found = $this->getState();

		$this->assertEquals(['avant' => [], 'après' => []], ['avant' => array_diff_assoc($state, $found), 'après' => array_diff_assoc($found, $state)], $message);

	}

	/**
	 * Sans `build()`, qui refuserait `admin` ou `visibility` : la dérive se pose comme un test la laisse,
	 * par le Lib.
	 */
	private function update(Role $eRole, array $values): void {

		$eRole->merge($values);

		RoleLib::update($eRole, array_keys($values));

	}

	/**
	 * Les colonnes que change chaque mise à jour d'un rôle de F1 par son identifiant, parmi des requêtes capturées.
	 */
	private function getWrittenProperties(array $queries): array {

		$ids = Role::model()
			->select('id')
			->whereStructure(FixtureLib::F1)
			->getCollection()
			->getIds();

		$written = [];

		foreach($queries as $query) {

			if(
				preg_match('/^UPDATE `[^`]+`\.`structureRole` AS `m1` SET (.+) WHERE id = (\d+)$/', $query, $match) === 1 and
				in_array((int)$match[2], $ids)
			) {
				preg_match_all('/`(\w+)` = /', $match[1], $matchProperties);
				$written[] = $matchProperties[1];
			}

		}

		return $written;

	}

	/**
	 * Pose la dérive sur un rôle de F1, puis vérifie qu'elle est nommée, seule, et que tout revient : le
	 * rôle, les autres rôles et le rôle de chaque membre.
	 *
	 * @param array $gaps Ce que `check()` doit dire, après le nom de la structure
	 */
	private function assertRestored(string $name, array $values, array $gaps): void {

		if($this->assertInPlace() === FALSE) {
			return;
		}

		$state = $this->getState();

		$this->update($this->getRole($name), $values);

		$this->assertEquals(array_map(fn(string $gap) => 'la structure '.FixtureLib::F1.' (F1) '.$gap, $gaps), FixtureLib::check([FixtureLib::F1]), 'chaque droit écarté est nommé, et rien d\'autre');

		$queries = \Database::capture(fn() => FixtureLib::apply());

		$this->assertEquals([array_keys($values)], $this->getWrittenProperties($queries), 'seuls les droits écartés sont écrits');
		$this->assertUnchanged($state, 'les rôles et ceux des membres sont ceux d\'avant la dérive');
		$this->assertEquals([], FixtureLib::check([FixtureLib::F1]), 'le décor est redressé');

	}

	/**
	 * L'incident du 2026-12-23, ses deux droits et ses deux valeurs.
	 */
	public function testDriftedRightsAreNamedAndRestored(): void {

		$this->assertRestored(RoleUi::getDefaultTemporary(), ['accounting' => Role::LIMITED, 'accountingProof' => FALSE], [
			'porte accounting = \'limited\' sur le rôle Saisonnier, attendu \'denied\'',
			'porte accountingProof = false sur le rôle Saisonnier, attendu true',
		]);

	}

	/**
	 * La comptabilité entière donnée au rôle Saisonnier en fait un second rôle de comptable, au plus petit
	 * identifiant : la comptable du décor garde le sien.
	 */
	public function testAccountantKeepsHerRole(): void {

		$this->assertRestored(RoleUi::getDefaultTemporary(), ['accounting' => Role::FULL], [
			'porte accounting = \'full\' sur le rôle Saisonnier, attendu \'denied\'',
		]);

	}

	/**
	 * Le rôle Saisonnier privé du planning n'a plus rien de ce qui le distingue : il se retrouve quand même.
	 */
	public function testPlanningRoleIsFoundWithoutPlanning(): void {

		$this->assertRestored(RoleUi::getDefaultTemporary(), ['planning' => Role::DENIED], [
			'porte planning = \'denied\' sur le rôle Saisonnier, attendu \'limited\'',
		]);

	}

	/**
	 * Un rôle que la création pose et qu'aucun membre du décor ne porte : des tests le prennent quand même.
	 */
	public function testRoleWithoutMemberIsRestored(): void {

		$this->assertRestored(RoleUi::getDefaultPermanent(), ['selling' => FALSE], [
			'porte selling = false sur le rôle Salarié, attendu true',
		]);

	}

	/**
	 * Toute colonne de droit, sur tout rôle posé à la création, dans une structure de chaque type. L'attendu
	 * est ce que la base portait avant la dérive, et non ce que rend la création : les deux se tiennent l'un l'autre.
	 */
	public function testEveryRightOfEveryRoleIsCompared(): void {

		$structures = [FixtureLib::F1, FixtureLib::B1, FixtureLib::G4, FixtureLib::G2, FixtureLib::A1];

		if($this->assertInPlace($structures) === FALSE) {
			return;
		}

		$properties = array_values(array_diff(Role::model()->getProperties(), ['id', 'name', 'fqn', 'structure', 'createdAt']));

		$cRole = Role::model()
			->select(Role::getSelection())
			->whereStructure('IN', $structures)
			->getCollection();

		$expected = [];

		foreach($cRole as $eRole) {

			$structure = $eRole['structure']['id'];
			$values = [];

			foreach($properties as $property) {

				$value = $eRole[$property];

				$values[$property] = is_bool($value) ?
					$value === FALSE :
					array_first(array_diff(Role::model()->getPropertyEnum($property), [$value]));

				$expected[] = 'la structure '.$structure.' ('.FixtureLib::DECOR[$structure]['code'].') porte '.$property.' = '.var_export($values[$property], TRUE).' sur le rôle '.$eRole['name'].', attendu '.var_export($value, TRUE);

			}

			$this->update($eRole, $values);

		}

		$gaps = FixtureLib::check($structures);

		sort($expected);
		sort($gaps);

		$this->assertEquals($structures, array_values(array_intersect($structures, $cRole->getColumnCollection('structure')->getIds())), 'chaque structure a des rôles à éprouver');
		$this->assertEquals($expected, $gaps, 'chaque droit écarté est nommé, et rien d\'autre');

	}

	/**
	 * Un type changé en base ne change ni les rôles attendus ni ce qui se lit d'un groupe : les deux viennent de
	 * `DECOR`, sans quoi le contrôle dirait absents des rôles présents, ou lirait un groupe que la structure n'est
	 * pas, et `apply()` s'arrêterait dessus.
	 */
	public function testDriftedTypeKeepsItsRoles(): void {

		$structures = [FixtureLib::F1, FixtureLib::G3];

		if($this->assertInPlace($structures) === FALSE) {
			return;
		}

		$state = $this->getState();

		$this->updateType(FixtureLib::G3, 'communityType', Structure::ACCOUNTING);

		foreach([Structure::SHOP, Structure::COMMUNITY] as $type) {

			$this->updateType(FixtureLib::F1, 'type', $type);

			$expected = [
				'la structure '.FixtureLib::F1.' (F1) porte type = \''.$type.'\', attendu \'producer\'',
				'la structure '.FixtureLib::G3.' (G3) porte communityType = \'accounting\', attendu \'network\'',
			];

			$this->assertEquals($expected, FixtureLib::check($structures), 'le type '.$type.' est nommé, et rien d\'autre');

			FixtureLib::apply();

			$this->assertEquals($expected, FixtureLib::check($structures), 'apply() va au bout et laisse le type '.$type);
			$this->assertUnchanged($state, 'les rôles de F1 et ceux de ses membres ne bougent pas sous le type '.$type);

		}

	}

	/**
	 * Sans `build()`, qui contrôlerait une saisie : le cas pose le type qu'une dérive laisserait.
	 */
	private function updateType(int $structure, string $property, string $value): void {

		$eStructure = Structure::model()
			->select(Structure::getSelection())
			->whereId($structure)
			->get();

		$eStructure[$property] = $value;

		StructureLib::update($eStructure, [$property]);

	}

	/**
	 * Un rôle que la création ne pose pas n'a pas de droits attendus : il n'est ni nommé ni touché.
	 */
	public function testRoleAddedByHandIsLeftAlone(): void {

		if($this->assertInPlace() === FALSE) {
			return;
		}

		// Sans `build()`, qui contrôlerait une saisie : ces droits sont ceux du cas, sans formulaire derrière eux
		RoleLib::create(new Role([
			'structure' => new Structure(['id' => FixtureLib::F1]),
			'name' => 'zzTest rôle',
			'planning' => Role::LIMITED,
			'accounting' => Role::FULL,
			'productionAnalyze' => TRUE,
		]));

		$state = $this->getState();

		$this->assertTrue($this->getRole('zzTest rôle')->notEmpty(), 'le rôle est créé');
		$this->assertEquals([], FixtureLib::check([FixtureLib::F1]), 'il n\'est pas nommé');

		FixtureLib::apply();

		$this->assertUnchanged($state, 'il garde ses droits, et rien d\'autre ne bouge');

	}

	/**
	 * Un rôle de la création qui manque et qu'aucun membre du décor ne porte n'est pas un écart.
	 */
	public function testMissingRoleWithoutMember(): void {

		if($this->assertInPlace() === FALSE) {
			return;
		}

		$fw = new \FailWatch();

		RoleLib::delete($this->getRole(RoleUi::getDefaultPermanent()));

		$this->assertTrue($fw->ok() and $this->getRole(RoleUi::getDefaultPermanent())->empty(), 'le rôle Salarié est effacé');

		$state = $this->getState();

		$this->assertEquals([], FixtureLib::check([FixtureLib::F1]), 'il n\'est pas nommé');

		FixtureLib::apply();

		$this->assertUnchanged($state, 'il n\'est pas recréé');

	}

	/**
	 * Un rôle porté par un membre et renommé ne se reconnait plus : il est nommé, et `apply()` refuse
	 * plutôt que de donner au membre un autre rôle.
	 */
	public function testRenamedRoleIsRefused(): void {

		if($this->assertInPlace() === FALSE) {
			return;
		}

		$this->update($this->getRole(RoleUi::getDefaultTemporary()), ['name' => 'zzTest saison']);

		$state = $this->getState();

		$this->assertEquals([
			'la structure '.FixtureLib::F1.' (F1) n\'a pas de rôle planning',
			'la structure '.FixtureLib::F1.' (F1) donne à '.self::EMAIL_PLANNING.' un autre rôle que planning',
		], FixtureLib::check([FixtureLib::F1]), 'le rôle introuvable est nommé');

		try {
			FixtureLib::apply();
			$this->assertFail('le décor se monte sans le rôle planning');
		} catch(\Exception $e) {
			$this->assertEquals('La structure '.FixtureLib::F1.' n\'a pas de rôle planning.', $e->getMessage(), 'le refus nomme le rôle');
		}

		$this->assertUnchanged($state, 'le membre garde le rôle renommé');

	}

}
?>
