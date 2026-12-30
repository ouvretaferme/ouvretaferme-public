<?php
namespace asset;

/**
 * Le panneau des frais d'une immobilisation (`asset/expense:doCreateCollection`) lit ses lignes et ses montants en
 * listes typées : une liste imbriquée, postée à la main (`operation[0][]=1`), se lit comme une liste absente et se
 * refuse comme un panneau sans ligne choisie, au lieu de faire tomber la page sur une erreur de type.
 *
 * Lancement : dev/test package=asset file=ExpenseNestedList
 */
class ExpenseNestedListTest extends AssetFixtureTest {

	public function testNestedListsAreRefused(): void {

		if($this->requireUser() === FALSE) {
			return;
		}

		$eAsset = self::asset(\financialYear\FinancialYearLib::getCurrentOpenFinancialYear());

		foreach([
			'operation' => ['asset' => (string)$eAsset['id'], 'operation' => [0 => ['1']], 'amount' => ['1' => '10']],
			'amount' => ['asset' => (string)$eAsset['id'], 'operation' => ['1'], 'amount' => ['1' => ['10']]],
		] as $name => $input) {

			$result = $this->executeCreate($input);

			$this->assertTrue(str_starts_with($result, \FailAction::class), $name.' imbriqué : un refus et non une erreur, rendu « '.$result.' »');

		}

	}

	/**
	 * La route telle que le panneau la poste, sous un membre de la structure, sans réduire l'entrée en texte : c'est la
	 * liste imbriquée qui est éprouvée. Rend la classe de l'action levée, suivie du nom du refus pour un `FailAction`, ou celle de l'erreur suivie de son message.
	 */
	private function executeCreate(array $input): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input + ['structure' => (string)static::STRUCTURE]];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'asset/expense:doCreateCollection'), new \stdClass());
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
