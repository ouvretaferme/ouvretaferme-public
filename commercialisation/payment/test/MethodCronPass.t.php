<?php
namespace payment;

/**
 * Une tâche permanente tourne une heure dans le même processus, et `MethodLib` y garde les modes de règlement d'une
 * structure. Le mode que le producteur ajoute entre deux passages, depuis son navigateur, est lu au passage suivant.
 * L'autre processus se joue par une écriture directe, qui n'oublie rien ici.
 *
 * Toutes les écritures vivent dans une transaction annulée par tearDown().
 *
 * Lancement : dev/test package=payment file=MethodCronPass
 */
class MethodCronPassTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return Method::model();
	}

	public function testMethodAddedBetweenTwoPassesIsRead(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		if($this->assertDecorPresent($eStructure->notEmpty(), 'la structure F1 du décor') === FALSE) {
			return;
		}

		$names = [];
		$pass = function() use($eStructure, &$names): void {
			$names[] = MethodLib::getByStructure($eStructure, online: NULL)->getColumn('name');
		};

		$this->playCronPass($pass);

		$eMethod = new Method(['structure' => $eStructure, 'name' => 'zzTest mode ajouté']);
		Method::model()->insert($eMethod);

		$this->playCronPass($pass);

		$this->assertTrue($names[0] !== [], 'prémisse : le premier passage lit les modes de la structure');
		$this->assertEquals(['zzTest mode ajouté'], array_values(array_diff($names[1], $names[0])));

	}

	/** Un passage, comme `\Page::executeCron()` le joue : ce que l'application pose avant, puis le geste. */
	private function playCronPass(\Closure $create): void {
		new \ReflectionMethod(\Page::class, 'doRun')->invoke(NULL, ['type' => 'cron', 'create' => $create], new \stdClass());
	}

}
