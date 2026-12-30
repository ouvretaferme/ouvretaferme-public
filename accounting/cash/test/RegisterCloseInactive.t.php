<?php
namespace cash;

/**
 * « Valider jusqu'au … » sur un cahier désactivé (lot audit3-mutation-caisse, audit du 19/12).
 *
 * L'écran ne propose plus la validation d'un cahier désactivé, mais l'identifiant du cahier vient du POST :
 * `register:doClose` le refuse par `Register::acceptClose()` dans le `validate` de la route, avant tout
 * verrou. `CheckAndCloseTest::testTheRouteRereadsTheGuard()` éprouve l'autre lecture de la même garde, sous
 * le verrou, sur un cahier désactivé après la lecture de la page.
 *
 * Le refus ne lit pas le régime : il tombe avant le message de succès, seul à dépendre du livre des recettes.
 *
 * Lancement : dev/test package=cash file=RegisterCloseInactive
 */
class RegisterCloseInactiveTest extends RegisterFixtureTest {

	protected function getMethod(): \payment\Method {

		return $this->once('method', fn() => $this->createMethod());

	}

	/** Un cahier désactivé avec un brouillon dans la période : la route refuse, sans valider le brouillon ni avancer la date validée. */
	public function testTheRouteRefusesAnInactiveRegister(): void {

		$this->setAdminOnline();

		$date = CashUi::getFirstDate();
		$closeDate = date('Y-m-t', strtotime($date));

		$eRegister = $this->createRegisterOpen();
		$closedAt = RegisterLib::getById($eRegister['id'])['closedAt'];

		// Sans build() : il vérifierait le type selon la source et les montants, ici cohérents, et le test ne veut qu'une ligne en brouillon datée dans la période
		$eCash = new Cash([
			'register' => $eRegister,
			'date' => $date,
			'type' => Cash::CREDIT,
			'source' => Cash::OTHER,
			'amountIncludingVat' => 12.0,
			'amountExcludingVat' => NULL,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
		]);

		CashLib::create($eCash);

		// Sans le Lib : le geste qui désactive n'est pas ce qui s'éprouve ici, seulement l'état qu'il laisse
		Register::model()->update($eRegister, ['status' => Register::INACTIVE]);

		$this->assertFalse(RegisterLib::getById($eRegister['id'])->acceptClose(), 'le cahier désactivé n\'accepte pas la validation');

		$this->assertEquals(\NotExpectedAction::class, $this->executeClose($eRegister, $closeDate), 'la route refuse le cahier');
		$this->assertFalse(Cash::model()->whereId($eCash['id'])->whereStatus(Cash::VALID)->exists(), 'le brouillon n\'est pas validé');
		$this->assertEquals($closedAt, RegisterLib::getById($eRegister['id'])['closedAt'], 'la date validée ne bouge pas');

	}

	/** Poste `register:doClose` comme le navigateur, et rend la classe de ce que la route lève. */
	private function executeClose(Register $eRegister, string $date): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		$request = ['id' => (string)$eRegister['id'], 'date' => $date, 'structure' => (string)static::STRUCTURE];

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $request, $request];

		ob_start();

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'cash/register:doClose'), new \stdClass());
			return 'aucune action';
		} catch(\Action $action) {
			return get_class($action);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			ob_end_clean();
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

	}

}
?>
