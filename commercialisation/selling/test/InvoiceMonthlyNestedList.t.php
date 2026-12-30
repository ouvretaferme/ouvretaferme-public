<?php
namespace selling;

/**
 * La facturation du mois (`selling/invoice:doCreateMonthly`) lit ses ventes en liste de textes : une liste imbriquée,
 * postée à la main (`sales[0][]=1`), se lit comme aucune vente choisie et se refuse, sans facture créée, au lieu de faire
 * tomber la page sur une erreur de type dans `explode()`.
 *
 * Toutes les écritures vivent dans une transaction annulée par tearDown().
 *
 * Lancement : dev/test package=selling file=InvoiceMonthlyNestedList
 */
class InvoiceMonthlyNestedListTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return Invoice::model();
	}

	public function testNestedSalesAreRefused(): void {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.admin@example.org')
			->get();

		if($this->assertDecorPresent($eUser->notEmpty(), 'le gérant du décor F1') === FALSE) {
			return;
		}

		$count = Invoice::model()->whereStructure(\structure\FixtureLib::F1)->count();

		$result = $this->executeCreate($eUser, ['sales' => [0 => ['1']]]);

		$this->assertTrue($result === \FailAction::class.' selling\\Invoice::emptySales', 'une liste de ventes imbriquée se lit comme aucune vente et se refuse, rendu « '.$result.' »');
		$this->assertEquals($count, Invoice::model()->whereStructure(\structure\FixtureLib::F1)->count(), 'aucune facture créée');

	}

	/**
	 * La route telle que le formulaire la poste, sous le gérant de F1, sans réduire l'entrée en texte : c'est la liste
	 * imbriquée qui est éprouvée. Rend la classe de l'action levée, suivie du nom du refus pour un `FailAction`, ou celle de l'erreur suivie de son message.
	 */
	private function executeCreate(\user\User $eUser, array $input): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		// La page lit la structure par INPUT(), dans l'entrée postée
		$input += ['date' => \Clock::date(), 'status' => Invoice::DRAFT, 'structure' => (string)\structure\FixtureLib::F1];

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input + ['structure' => (string)\structure\FixtureLib::F1]];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'selling/invoice:doCreateMonthly'), new \stdClass());
			return 'aucune action';
		} catch(\FailAction $action) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return \FailAction::class.' '.(is_string($fail) ? $fail : $fail->getLast());
		} catch(\Action $action) {
			return get_class($action);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

}
?>
