<?php
namespace structure;

/**
 * Le journal des appels d'une clé et les envois d'un abonnement, en cartes au téléphone. Chaque donnée d'une colonne du
 * bureau garde une place dans la carte, la carte d'un appel ouvre sa réponse, et celle d'un envoi en échec ouvre le menu
 * qui le renvoie.
 *
 * Le rendu à 360 px se juge dans Chrome : aucun cas ne le lit. Tout est posé en mémoire, sans base.
 *
 * Lancement : dev/test package=structure file=PhoneApiKey
 */
class PhoneApiKeyTest extends \Test {

	/**
	 * Quatre appels de quatre clés, à quatre dates. Une date sans son jour, une clé ou une durée perdue avec sa colonne, ou
	 * prise à l'appel voisin, se lisent dans la différence. Une durée porte une virgule et trois décimales, le dernier zéro
	 * compris, comme celle d'un envoi.
	 */
	public function testACallKeepsEachColumn(): void {

		$rows = $this->getRows($this->getHistory());

		$this->assertEquals([
			['24/12/2026 à 08:41:12', '200 GET /0.1beta/productList?start=1&limit=20', 'Synchronisation des ventes', '0,128 s'],
			['23/12/2026 à 19:02:30', 'Interrompu GET /0.1beta/saleList', 'Carnet de tunnel'],
			['02/01/2026 à 07:15:44', '422 POST /0.1beta/sale', 'Application tierce', '0,053 s'],
			['01/01/2026 à 22:40:09', '200 GET /0.1beta/customerList', 'Relevé du soir', '0,070 s']
		], array_map(fn(\Dom\Element $row) => $this->read($row, '.util-table-stack-card-only'), $rows), 'au bureau, la date entière, l\'appel, la clé et la durée');

		$this->assertEquals([
			['200 GET /0.1beta/productList?start=1&limit=20', 'Synchronisation des ventes · 0,128 s', '24/12 08:41'],
			['Interrompu GET /0.1beta/saleList', 'Carnet de tunnel', '23/12 19:02'],
			['422 POST /0.1beta/sale', 'Application tierce · 0,053 s', '02/01 07:15'],
			['200 GET /0.1beta/customerList', 'Relevé du soir · 0,070 s', '01/01 22:40']
		], array_map(fn(\Dom\Element $row) => $this->read($row, '.util-table-stack-table-only'), $rows), 'au téléphone, l\'appel, sa clé et sa durée dessous, et la date courte');

	}

	/**
	 * Au téléphone, le lien d'un appel couvre toute sa carte. Un lien pris au voisin ouvrirait la réponse d'un autre appel, et
	 * une carte sans réponse qui garderait un lien ne ferait rien au toucher : celle d'un appel interrompu, et celle d'un appel
	 * réussi dont le corps s'est effacé avant la ligne.
	 */
	public function testACallOpensItsOwnResponse(): void {

		$opened = [];

		foreach($this->getRows($this->getHistory()) as $row) {

			$link = $row->querySelector('a.util-link-cover');
			$opened[] = [$link?->getAttribute('data-url'), $link?->getAttribute('data-log'), $row->querySelector('.apiKey-log-response')->id];

		}

		$this->assertEquals([
			['/structure/apiKey:logResponse?structure='.FixtureLib::F1.'&id=501', '501', 'apiKey-log-response-501'],
			[NULL, NULL, 'apiKey-log-response-502'],
			['/structure/apiKey:logResponse?structure='.FixtureLib::F1.'&id=503', '503', 'apiKey-log-response-503'],
			[NULL, NULL, 'apiKey-log-response-504']
		], $opened, 'chaque carte ouvre sa réponse, à sa place, et les appels sans réponse n\'en ouvrent aucune');

	}

	/**
	 * Quatre envois : reçu du premier coup, reçu à la deuxième tentative, en échec, pas encore parti. Au téléphone,
	 * « 1 tentative sur 8 » se lirait sur presque tous les rangs : le nombre n'y parait qu'à partir de la deuxième. La cause
	 * d'un échec, que le bureau lit aussi, y tient la même ligne que sa durée.
	 */
	public function testADeliveryTellsItsTriesFromTheSecond(): void {

		$rows = $this->getRows($this->getDeliveries(TRUE));

		$this->assertEquals([
			['200 Intervention faite', '0,231 s', '08:41'],
			['200 Vérification de l\'adresse', '0,199 s · 2 tentatives sur 3', '07:12'],
			['Échec Commande reçue', 'Délai de réponse dépassé · 1,042 s · 8 tentatives sur 8', '06:30'],
			['En attente Message d\'essai', '05:02']
		], array_map(function(\Dom\Element $row): array {

			$cells = $this->read($row, '.util-table-stack-table-only, .util-list-swipe, .util-table-row-menu, .dropdown-list');
			$moment = explode(' ', array_pop($cells));

			return [...$cells, end($moment)];

		}, $rows), 'au téléphone, la cause, la durée, puis les tentatives à partir de la deuxième');

		$this->assertEquals([
			['200 Intervention faite', 'Tentative 1 sur 8', '0,231 s'],
			['200 Vérification de l\'adresse', 'Tentative 2 sur 3', '0,199 s'],
			['Échec Commande reçue', 'Délai de réponse dépassé', 'Tentative 8 sur 8', '1,042 s', 'Renvoyer'],
			['En attente Message d\'essai', 'Tentative 0 sur 3']
		], array_map(fn(\Dom\Element $row) => array_slice($this->read($row, '.util-table-stack-card-only, .util-list-swipe'), 1), $rows), 'au bureau, après la date, chaque valeur une fois, dans sa colonne');

	}

	/**
	 * Le renvoi d'un échec se trouve à trois places, le bouton du bureau, le menu que la carte ouvre et le glissé, et chacune
	 * vise l'envoi de son rang. Un envoi reçu, ou un abonnement qui ne renvoie plus rien, n'en a aucune.
	 */
	public function testAFailureIsResentFromEachPlace(): void {

		$read = fn(array $rows): array => array_map(fn(\Dom\Element $row) => [
			'carte' => $row->classList->contains('util-table-row-open'),
			'bureau' => $this->getResend($row, '.util-table-stack-table-only > a.btn'),
			'menu' => $this->getResend($row, '.util-table-stack-card-only > .util-table-row-menu + .dropdown-list > a.dropdown-item'),
			'glissé' => $this->getResend($row, '.util-list-swipe > a'),
			'gestes' => $row->querySelectorAll('[data-ajax]')->length
		], $rows);

		$none = ['carte' => FALSE, 'bureau' => NULL, 'menu' => NULL, 'glissé' => NULL, 'gestes' => 0];
		$resend = '/structure/apiKey:doWebhookResend '.FixtureLib::F1.' 603';

		$this->assertEquals(
			[$none, $none, ['carte' => TRUE, 'bureau' => $resend, 'menu' => $resend, 'glissé' => $resend, 'gestes' => 3], $none],
			$read($this->getRows($this->getDeliveries(TRUE))),
			'le seul échec se renvoie, des trois places'
		);

		$this->assertEquals(
			[$none, $none, $none, $none],
			$read($this->getRows($this->getDeliveries(FALSE))),
			'un abonnement qui ne renvoie plus rien n\'en propose aucune'
		);

	}

	private function getResend(\Dom\Element $row, string $selector): ?string {

		$link = $row->querySelector($selector);

		return ($link === NULL) ? NULL : $link->getAttribute('data-ajax').' '.$link->getAttribute('post-structure').' '.$link->getAttribute('post-id');

	}

	/**
	 * Le texte de chaque part d'un rang, dans l'ordre, sans ce que `$hidden` cache. La part d'un appel se lit dans sa cellule,
	 * faite d'une ligne et de sa précision.
	 *
	 * @return string[]
	 */
	private function read(\Dom\Element $row, string $hidden): array {

		$row = $row->cloneNode(TRUE);

		foreach(iterator_to_array($row->querySelectorAll($hidden.', .apiKey-log-response')) as $element) {
			$element->remove();
		}

		$texts = [];

		foreach($row->querySelectorAll('td') as $cell) {

			$parts = ($cell->querySelector('.apiKey-log-line') === NULL) ? [$cell] : iterator_to_array($cell->children);

			foreach($parts as $part) {
				$texts[] = trim(preg_replace('/\s+/u', ' ', $part->textContent));
			}

		}

		// Un appel interrompu n'a pas de durée, et la dernière cellule d'un envoi, qui porte ses gestes, est vide sans eux
		return array_values(array_filter($texts));

	}

	/**
	 * @return \Dom\Element[]
	 */
	private function getRows(string $html): array {

		return iterator_to_array(
			\Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR)->querySelectorAll('tbody > tr'),
			FALSE
		);

	}

	private function getHistory(): string {

		$cLog = new \Collection([
			new \api\Log([
				'id' => 501, 'status' => \api\Log::SUCCESS, 'responseStatusCode' => 200, 'requestMethod' => 'get', 'requestUrl' => '/0.1beta/productList?start=1&limit=20',
				'time' => 0.1284, 'hasResponseBody' => TRUE, 'createdAt' => '2026-12-24 08:41:12',
				'token' => new \api\AccessToken(['id' => 1, 'name' => 'Synchronisation des ventes'])
			]),
			new \api\Log([
				'id' => 502, 'status' => \api\Log::CREATED, 'responseStatusCode' => NULL, 'requestMethod' => 'get', 'requestUrl' => '/0.1beta/saleList',
				'time' => NULL, 'hasResponseBody' => FALSE, 'createdAt' => '2026-12-23 19:02:30',
				'token' => new \api\AccessToken(['id' => 2, 'name' => NULL, 'client' => new \api\Client(['id' => 9, 'name' => 'Carnet de tunnel'])])
			]),
			new \api\Log([
				'id' => 503, 'status' => \api\Log::ERROR, 'responseStatusCode' => 422, 'requestMethod' => 'post', 'requestUrl' => '/0.1beta/sale',
				'time' => 0.0531, 'hasResponseBody' => TRUE, 'createdAt' => '2026-01-02 07:15:44',
				'token' => new \api\AccessToken()
			]),
			new \api\Log([
				'id' => 504, 'status' => \api\Log::SUCCESS, 'responseStatusCode' => 200, 'requestMethod' => 'get', 'requestUrl' => '/0.1beta/customerList',
				'time' => 0.0702, 'hasResponseBody' => FALSE, 'createdAt' => '2026-01-01 22:40:09',
				'token' => new \api\AccessToken(['id' => 3, 'name' => 'Relevé du soir'])
			])
		]);

		return new \ReflectionMethod(ApiKeyUi::class, 'getHistory')->invoke(new ApiKeyUi(), new Structure(['id' => FixtureLib::F1]), $cLog, 4, 0, 1.0);

	}

	private function getDeliveries(bool $resend): string {

		$delivery = fn(int $id, string $status, ?int $code, int $tries, ?float $time, string $kind, ?string $type, string $hour) => new \api\WebhookDelivery([
			'id' => $id,
			'webhook' => new \api\Webhook(['id' => 40]),
			'status' => $status,
			'code' => $code,
			'tries' => $tries,
			'time' => $time,
			'error' => ($status === \api\WebhookDelivery::FAILED) ? \api\WebhookDelivery::TIMEOUT : NULL,
			'kind' => $kind,
			'event' => ($type === NULL) ? new \api\WebhookEvent() : new \api\WebhookEvent(['type' => $type]),
			'nextTryAt' => NULL,
			'resentAt' => NULL,
			// Un envoi se renvoie tant que son événement se garde : la veille, quel que soit le jour où le test se joue
			'createdAt' => date('Y-m-d', strtotime('yesterday')).' '.$hour.':12'
		]);

		$h = '<table><tbody>';

			foreach([
				$delivery(601, \api\WebhookDelivery::SUCCESS, 200, 1, 0.2314, \api\WebhookDelivery::EVENT, 'series.task.done', '08:41'),
				$delivery(602, \api\WebhookDelivery::SUCCESS, 200, 2, 0.1987, \api\WebhookDelivery::VERIFY, NULL, '07:12'),
				$delivery(603, \api\WebhookDelivery::FAILED, NULL, 8, 1.0421, \api\WebhookDelivery::EVENT, 'shop.sale.received', '06:30'),
				$delivery(604, \api\WebhookDelivery::PENDING, NULL, 0, NULL, \api\WebhookDelivery::TEST, NULL, '05:02')
			] as $eWebhookDelivery) {
				$h .= new \ReflectionMethod(WebhookUi::class, 'getDelivery')->invoke(new WebhookUi(), new Structure(['id' => FixtureLib::F1]), $eWebhookDelivery, $resend);
			}

		$h .= '</tbody></table>';

		return $h;

	}

}
?>
