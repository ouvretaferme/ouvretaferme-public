<?php
namespace data;

/**
 * Les bases que `data/schema` lit (`SchemaInstallLib::getBases()`) : la base commune, puis celle de chaque structure, avec
 * les seules tables qu'elle doit porter. Elles se lisent par leur nom, sans être ouvertes ni écrites ; la version et la
 * comptabilité d'une structure du décor changent dans la transaction du test. Ce que la commande y pose est éprouvé par
 * `SchemaInstallTest`, sur des bases à elle.
 *
 * Lancement : dev/test package=data file=SchemaInstallBases
 */
class SchemaInstallBasesTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Structure::model();
	}

	/**
	 * Les vraies bases, lues par leur nom sans être ouvertes ni écrites.
	 */
	public function testBases(): void {

		$base = \structure\StructureSetting::getDatabaseName(new \structure\Structure(['id' => \structure\FixtureLib::F1]));

		$common = SchemaInstallLib::getBases('product');
		$this->assertEquals([\structure\Structure::model()->getDatabase()], array_keys($common), 'un package de la base commune');
		$this->assertTrue(in_array('product\Unit', array_map(fn(\ModuleModel $model) => $model->getModule(), $common[\structure\Structure::model()->getDatabase()]['models'])), 'avec ses modules');

		$structures = SchemaInstallLib::getBases('note', 'Note');

		if($this->assertDecorPresent(array_key_exists($base, $structures), 'la base de la structure du décor') === FALSE) {
			return;
		}

		$this->assertFalse(array_key_exists(\structure\Structure::model()->getDatabase(), $structures), 'un package de structure ne lit pas la base commune');
		$this->assertEquals(['note\Note'], array_map(fn(\ModuleModel $model) => $model->getModule(), $structures[$base]['models']), 'le seul module nommé');
		$this->assertFalse($structures[$base]['late'], 'une structure au niveau du code');

		foreach([['', 'Note'], ['note', 'Inconnu'], ['inconnu', '']] as [$package, $module]) {
			try {
				SchemaInstallLib::getBases($package, $module);
				$this->assertFail('package='.$package.' module='.$module.' est accepté');
			} catch(\Exception $e) {
				$this->assertTrue(str_contains($e->getMessage(), $package === '' ? 'se donne avec son package=' : 'aucun module ne répond'), $e->getMessage());
			}
		}

	}

	/**
	 * La version et la comptabilité d'une structure du décor, changées : sa base se dit en retard, et ses tables
	 * comptables ne se lisent que si elle a la comptabilité.
	 */
	public function testBasesFollowTheStructure(): void {

		$eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F1]);
		$base = \structure\StructureSetting::getDatabaseName($eStructure);

		if($this->assertDecorPresent(array_key_exists($base, SchemaInstallLib::getBases('note')), 'la base de la structure du décor') === FALSE) {
			return;
		}

		// Hors de `build()`, qui n'écrit ni la version ni la comptabilité d'une structure : ce sont les états éprouvés
		\structure\Structure::model()->update($eStructure, ['version' => MigrateLib::VERSION * 10 - 5]);
		$this->assertTrue(SchemaInstallLib::getBases('note')[$base]['late'], 'une version avant celle du code');

		\structure\Structure::model()->update($eStructure, ['version' => MigrateLib::VERSION * 10]);
		$this->assertFalse(SchemaInstallLib::getBases('note')[$base]['late'], 'la version du code');

		// Sans l'application comptable, aucune table comptable à lire
		foreach(\structure\StructureSetting::hasAccountingApp() ? [TRUE, FALSE] : [] as $hasAccounting) {

			\structure\Feature::model()->whereStructure($eStructure)->update(['hasAccounting' => $hasAccounting]);

			$this->assertEquals($hasAccounting, array_key_exists($base, SchemaInstallLib::getBases('account')), 'les tables comptables sont lues : '.($hasAccounting ? 'oui' : 'non'));
			$this->assertTrue(array_key_exists($base, SchemaInstallLib::getBases('note')), 'les autres le sont toujours');

		}

	}

	/**
	 * La comptabilité allumée sur une base qui ne l'a jamais reçue : une base de dev recréée, où seules sont nées les
	 * tables des migrations. Rien n'y est proposé, et la commande le dit.
	 */
	public function testAccountingNeverInstalledIsToldAndNotRead(): void {

		if(\structure\StructureSetting::hasAccountingApp() === FALSE) {
			$this->assertEquals([], \structure\StructureSetting::getAccountingPackages(), 'sans l\'application, aucun package comptable');
			return;
		}

		$eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F3]);
		$base = \structure\StructureSetting::getDatabaseName($eStructure);

		if($this->assertDecorPresent(SchemaLib::hasDatabase($base) and SchemaLib::hasTable($base, \journal\JournalCode::model()->getTable()) === FALSE, 'la structure du décor sans comptabilité, avec sa base') === FALSE) {
			return;
		}

		\structure\Structure::model()->update($eStructure, ['version' => MigrateLib::VERSION * 10]);
		\structure\Feature::model()->whereStructure($eStructure)->update(['hasAccounting' => TRUE]);

		$bases = SchemaInstallLib::getBases('account');
		$this->assertEquals([], $bases[$base]['models'], 'aucune table comptable n\'est lue');

		$result = SchemaInstallLib::play([$base => $bases[$base]], isWrite: FALSE);
		$this->assertEquals([0, [$base.' : comptabilité activée sans que sa base l\'ait reçue, ses tables comptables ne sont pas lues']], [$result['code'], $result['lines']], 'une comptabilité jamais posée');
		$this->assertTrue(str_starts_with($result['end'], 'REUSSI : 0 base(s) lue(s), '), $result['end']);

	}

}
?>
