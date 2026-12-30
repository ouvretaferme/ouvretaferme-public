<?php
namespace account;

/**
 * La recherche de comptes (`account/index:query`) lit ses listes postées en listes typées : une liste imbriquée,
 * postée à la main (`classPrefixes[0][]=6`), se lit comme une liste absente au lieu de faire tomber la page sur une
 * erreur de type.
 *
 * Lancement : dev/test package=account file=AccountQueryNestedList
 */
class AccountQueryNestedListTest extends AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testNestedListsAreRead(): void {

		foreach(['classPrefixes', 'classExclude', 'accountAlready'] as $name) {

			$result = $this->executeQuery(['query' => '6', $name => [0 => ['6']]]);

			$this->assertEquals(\ViewAction::class, $result, $name.' imbriqué : la recherche répond');

		}

	}

	/**
	 * La route telle que le navigateur l'appelle, sous l'administrateur de F5, sans réduire l'entrée en texte : c'est la
	 * liste imbriquée qui est éprouvée. Rend la classe de l'action levée, ou celle de l'erreur suivie de son message.
	 */
	private function executeQuery(array $input): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail('decor.f5.admin@example.org')->get());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input + ['structure' => (string)static::STRUCTURE]];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'account/index:query'), new \stdClass());
			return 'aucune action';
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
