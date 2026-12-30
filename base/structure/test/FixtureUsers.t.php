<?php
namespace structure;

/**
 * Les comptes du décor restent au décor : aucune adhésion à une structure qu'il ne sème pas, aucune
 * colonne de vue écartée de son défaut (`FixtureLib::checkUsers()`).
 *
 * Un rouge ici dit que le décor a dérivé, pas que le lot en cours est faux : un script de recette ou
 * un écran a emprunté un compte `decor.%`, et les tests qui comptent ses adhésions ou ses vues
 * rougiront à leur tour sans rapport visible. Le message nomme le compte, la structure et la ligne,
 * de quoi retrouver qui les a posées. Un défaut du schéma changé sans reprise les fait dériver aussi, et
 * `structure/fixture write=1` remet les vues.
 *
 * Lancement : dev/test package=structure file=FixtureUsers
 */
class FixtureUsersTest extends \dev\TransactionTest {

	/** Un compte du décor, membre d'aucune structure. */
	const EMAIL_ALONE = 'decor.sans.structure@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return Member::model();
	}

	/**
	 * `apply()` crée ce qui manque au décor, et son `CREATE DATABASE` ou ses `CREATE TABLE` valideraient la
	 * transaction du cas avec la dérive qu'il pose. Une adhésion hors du décor, qu'il laisse, fausserait le cas.
	 */
	private function assertInPlace(): bool {

		$gaps = [
			...FixtureLib::check(),
			...array_filter(FixtureLib::checkUsers(), fn(string $gap) => str_ends_with($gap, 'que le décor ne sème pas')),
		];

		return $this->assertDecorPresent($gaps === [], 'tout le décor en place avant le cas, or '.implode(' · ', $gaps));

	}

	/** Une structure hors du décor, avec les rôles de sa création. */
	private function createStructure(): int {

		$eStructure = new Structure([
			'name' => 'zzTest hors du décor',
			'legalEmail' => 'zztest.hors.decor@example.org',
			'type' => Structure::PRODUCER,
			'producerType' => Structure::REAL,
		]);

		// Sans build(), qui jugerait la saisie du formulaire de création, ni StructureLib::create(), dont le CREATE DATABASE
		// validerait la transaction : le cas ne lit que la ligne de la structure, ses rôles et son adhésion
		Structure::model()->insert($eStructure);

		RoleLib::createForStructure($eStructure);

		return $eStructure['id'];

	}

	/**
	 * Le compte sans structure devient administrateur, par le geste de l'écran. Une adhésion vide quand le compte ou le
	 * rôle manque.
	 */
	private function createMember(int $structure): Member {

		$eUser = \user\UserLib::getByEmail(self::EMAIL_ALONE);
		$eStructure = new Structure(['id' => $structure]);
		$eRole = RoleLib::getOne($eStructure, 'admin');

		if($this->assertDecorPresent($eUser->notEmpty() and $eRole->notEmpty(), 'le compte '.self::EMAIL_ALONE.' et le rôle admin de la structure '.$structure) === FALSE) {
			return new Member();
		}

		$eMember = new Member([
			'user' => $eUser,
			'structure' => $eStructure,
			'role' => $eRole,
			'status' => Member::IN,
		]);

		$fw = new \FailWatch();

		MemberLib::create($eMember);

		// Un doublon refusé arrête le cas, qui se jugerait sans son membre
		$fw->validate();

		return $eMember;

	}

	/**
	 * Toutes les colonnes d'une adhésion, un élément par son identifiant.
	 */
	private function getRow(string $email, int $structure): array {

		$properties = Member::model()->getProperties();

		$eMember = Member::model()
			->select($properties)
			->whereUser(\user\UserLib::getByEmail($email))
			->whereStructure($structure)
			->get();

		return array_map(fn(mixed $value) => ($value instanceof \Element) ? $value['id'] : $value, $eMember->extracts($properties));

	}

	/**
	 * Les vues, lues dans le schéma : une colonne ajoutée plus tard entre dans les cas.
	 */
	private function getProperties(): array {
		return array_values(array_filter(Member::model()->getProperties(), fn(string $property) => str_starts_with($property, 'view')));
	}

	private function getValueMoved(string $property): mixed {

		$default = Member::model()->getDefaultValue($property);

		return match(Member::model()->getPropertyType($property)) {
			'bool' => $default === FALSE,
			'enum' => array_first(array_diff(Member::model()->getPropertyEnum($property), [$default])),
			'json' => [],
			'text8' => 'zzTest',
			'int8', 'int16' => 12,
		};

	}

	/**
	 * Pose la dérive comme un écran la laisse, sans `build()` qui refuserait certaines de ces valeurs.
	 */
	private function move(string $email, int $structure, array $values): void {

		$eMember = new Member(['id' => $this->getRow($email, $structure)['id']] + $values);

		MemberLib::update($eMember, array_keys($values));

	}

	public function testAccountsStayInTheDecor(): void {

		$this->assertEquals([], FixtureLib::checkUsers(), 'les comptes du décor ont dérivé hors de FixtureLib::DECOR : retirer l\'adhésion en trop, remettre les colonnes par structure/fixture write=1, et donner un compte à soi au script qui les a posées (FixtureLib::assertRecetteUser())');

	}

	public function testCheckNamesAMovedView(): void {

		$eMember = Member::model()
			->select('id')
			->join(\user\User::model(), 'm1.user = m2.id')
			->where('m2.email', FixtureLib::AUTHOR)
			->where('m1.structure', FixtureLib::F1)
			->get();

		$this->assertTrue($eMember->notEmpty(), 'le compte '.FixtureLib::AUTHOR.' est membre de F1');

		// Le témoin pose une vue que l'écran du planning écrirait : MemberLib n'a pas de chemin qui
		// la change hors d'une requête, et build() n'a rien à refuser sur cette valeur.
		Member::model()->update($eMember, ['viewPlanningHideDone' => TRUE]);

		$gaps = FixtureLib::checkUsers();

		// La ligne de l'adhésion nomme aussi les autres colonnes écartées sur la base où le test tourne
		$prefix = 'le compte '.FixtureLib::AUTHOR.' porte sur la structure '.FixtureLib::F1.' (structureMember '.$eMember['id'].') ';
		$gapsMember = array_filter($gaps, fn(string $gap) => str_starts_with($gap, $prefix));

		$this->assertTrue(
			count($gapsMember) === 1 and in_array('viewPlanningHideDone', explode(', ', substr(array_first($gapsMember), strlen($prefix), -strlen(' hors de leur défaut'))), TRUE),
			'la vue changée est nommée : '.implode(' · ', $gaps)
		);

	}

	public function testNewMembershipStaysAtDefault(): void {

		$eMember = $this->createMember(FixtureLib::F1);

		if($eMember->empty()) {
			return;
		}

		$gaps = array_filter(FixtureLib::checkUsers(), fn(string $gap) => str_contains($gap, '(structureMember '.$eMember['id'].')'));

		$this->assertEquals([], array_values($gaps), 'une adhésion que MemberLib::create() vient de poser reste au défaut');

	}

	/**
	 * Chaque vue est nommée hors de son défaut, l'ancien défaut compris, puis remise. Rien d'autre ne bouge sur
	 * l'adhésion, ni la dernière visite, qu'une page ouverte sous ce compte écrit.
	 */
	public function testApplyResetsEveryView(): void {

		if($this->assertInPlace() === FALSE) {
			return;
		}

		// Ce que la base porte déjà hors de son défaut part avant le cas
		FixtureLib::apply();

		$this->assertEquals([], FixtureLib::checkUsers(), 'apply() remet tous les comptes au défaut');

		// Pas des vues : ces colonnes restent, hors de leur défaut elles aussi, et aucune n'est nommée
		$this->move(FixtureLib::AUTHOR, FixtureLib::F1, ['visitedAt' => '2026-01-05 08:00:00', 'favorite' => TRUE, 'helpers' => ['zzTest'], 'notificationsUnseen' => 3, 'notifications' => ['zzTest']]);

		// Une adhésion neuve porte des colonnes de Séries cochées, qu'`apply()` accepte mais ne rend pas après une dérive
		$this->move(FixtureLib::AUTHOR, FixtureLib::F1, ['viewSeriesColumns' => NULL]);

		$row = $this->getRow(FixtureLib::AUTHOR, FixtureLib::F1);
		$properties = $this->getProperties();

		$this->move(FixtureLib::AUTHOR, FixtureLib::F1, array_combine($properties, array_map($this->getValueMoved(...), $properties)));

		$this->assertEquals(
			['le compte '.FixtureLib::AUTHOR.' porte sur la structure '.FixtureLib::F1.' (structureMember '.$row['id'].') '.implode(', ', $properties).' hors de leur défaut'],
			FixtureLib::checkUsers(),
			'chaque colonne écartée est nommée'
		);

		$this->assertEquals(1, FixtureLib::apply(), 'l\'adhésion est remise en une écriture');
		$this->assertEquals([], FixtureLib::checkUsers(), 'le compte est revenu au défaut');

		$rowReset = $this->getRow(FixtureLib::AUTHOR, FixtureLib::F1);

		$this->assertEquals($row, $rowReset, 'l\'adhésion est celle d\'avant la dérive, toutes colonnes comprises');

		$this->assertEquals(0, FixtureLib::apply(), 'un second passage n\'écrit rien');

		// Une adhésion créée aujourd'hui porte les mêmes vues que l'adhésion remise
		if($this->createMember(FixtureLib::F1)->empty()) {
			return;
		}

		$expected = array_intersect_key($this->getRow(self::EMAIL_ALONE, FixtureLib::F1), array_flip($properties));

		// La création coche des colonnes de Séries, que le schéma laisse vides
		$expected['viewSeriesColumns'] = NULL;

		$this->assertEquals($expected, array_intersect_key($rowReset, array_flip($properties)), 'l\'adhésion remise porte les vues d\'une adhésion neuve, colonnes de Séries mises à part');

	}

	/**
	 * Une vue d'un compte sorti de l'équipe : `apply()` ne s'arrête pas aux membres présents.
	 */
	public function testApplyResetsAViewOfAGhost(): void {

		if($this->assertInPlace() === FALSE) {
			return;
		}

		FixtureLib::apply();

		$email = array_first(FixtureLib::DECOR[FixtureLib::F4]['ghosts']);
		$row = $this->getRow($email, FixtureLib::F4);

		$this->move($email, FixtureLib::F4, ['viewPlanningHideDone' => TRUE]);

		$this->assertEquals(1, FixtureLib::apply(), 'la vue est remise en une écriture');
		$this->assertEquals($row, $this->getRow($email, FixtureLib::F4), 'le fantôme est celui d\'avant la dérive');

	}

	/**
	 * Une adhésion hors du décor est nommée, et `apply()` n'y écrit rien : elle peut tenir à une structure réelle.
	 */
	public function testApplyLeavesAMembershipOutsideTheDecor(): void {

		if($this->assertInPlace() === FALSE) {
			return;
		}

		$structure = $this->createStructure();

		if($this->createMember($structure)->empty()) {
			return;
		}

		$this->move(self::EMAIL_ALONE, $structure, ['viewPlanningHideDone' => TRUE]);

		$row = $this->getRow(self::EMAIL_ALONE, $structure);

		FixtureLib::apply();

		$this->assertEquals($row, $this->getRow(self::EMAIL_ALONE, $structure), 'apply() n\'écrit pas hors du décor');
		$this->assertEquals(['le compte '.self::EMAIL_ALONE.' est membre de la structure '.$structure.', que le décor ne sème pas'], FixtureLib::checkUsers(), 'l\'adhésion est nommée');

	}

}
?>
