<?php
namespace dev;

/**
 * Les erreurs datées que comptent les cas du nombre d'erreurs par jour, sous un message propre au test.
 *
 * Un trait, pour les deux classes qui n'ont pas à hériter l'une de l'autre. Il vit hors d'un `.t.php`, que le lanceur
 * instancierait (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait ErrorMonitoringDayFixture {

	private string $message;

	private array $adminInitial;

	private array $getInitial;

	protected function getTransactionModel(): \ModuleModel {
		return Error::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->adminInitial = \user\UserSetting::$admin;
		$this->getInitial = $_GET;
		$this->message = 'zzCompte par jour '.uniqid();

	}

	public function tearDown(): void {

		\user\UserSetting::$admin = $this->adminInitial;
		\user\ConnectionLib::setOnline(new \user\User());
		$_GET = $this->getInitial;

		parent::tearDown();

	}

	/** Les jours sont comparés sans leur ordre : la page les lit par leur date. */
	private function assertDays(array $expected, ?array $days, string $message): void {

		if($days !== NULL) {

			ksort($days);

			foreach($days as $status => $statusDays) {
				ksort($days[$status]);
			}

		}

		ksort($expected);

		$this->assertEquals($expected, $days, $message);

	}

	/** Écrite sans `ErrorPhpLib`, qui poserait la date et les paramètres de la requête en cours. */
	private function createError(string $createdAt, array $values = []): Error {

		$eError = new Error($values + [
			'message' => $this->message,
			'code' => 'Warning',
			'app' => 'otf',
			'data' => [],
			'mode' => 'http',
			'type' => Error::PHP,
			'request' => '/',
			'createdAt' => $createdAt,
			'user' => new \user\User()
		]);

		Error::model()->insert($eError);

		return $eError;

	}

}
?>
