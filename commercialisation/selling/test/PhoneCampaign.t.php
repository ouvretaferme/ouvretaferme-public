<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * La fiche d'une campagne d'e-mails (`/selling/campaign:get`), au téléphone et au bureau : à qui elle est partie, à qui
 * elle ne l'est pas et pourquoi, ce qu'il est advenu de chaque e-mail, et les gestes que son état permet.
 *
 * Un cas ne lit que ce que la largeur montre (`PhoneFixture`). Le rendu et le toucher se jugent dans Chrome.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(). Aucun e-mail ne part, et aucune campagne programmée ne
 * s'écrit, même dans la transaction : la base de dev est partagée, et la tâche de fond envoie ce qu'elle y trouve programmé.
 * Cet état se pose sur ce que la page a lu (`getRecord()`).
 *
 * Lancement : dev/test package=selling file=PhoneCampaign
 */
class PhoneCampaignTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;
	use \main\PhoneFixture;

	const REFUSED = ['zztest-refus-un@example.org', 'zztest-refus-deux@example.org'];
	const LIMITED = ['zztest-limite@example.org'];

	protected function getTransactionModel(): \ModuleModel {
		return Campaign::model();
	}

	/**
	 * Un e-mail par issue, ouvert cette année, ouvert l'an dernier et signalé indésirable compris : une issue prise à la
	 * ligne voisine, une année tue ou un signalement oublié s'y lit.
	 */
	public function testEachAddressTellsWhatBecameOfItsEmail(): void {

		$this->setClock('2026-06-15 10:00:00');

		$eCampaign = $this->createCampaign(['consent' => self::REFUSED, 'limited' => self::LIMITED]);

		// Ce que le téléphone montre à côté de l'adresse, puis ce que le bureau montre quand il en dit plus
		$outcomes = [
			'zztest-a@example.org' => [\mail\Email::ERROR_BLOCKED, NULL, ['Bloqué', 'Le service d\'envoi a bloqué l\'e-mail']],
			'zztest-b@example.org' => [\mail\Email::ERROR_BOUNCE, NULL, ['Bloqué', 'L\'adresse e-mail n\'est pas joignable']],
			'zztest-c@example.org' => [\mail\Email::ERROR_INVALID, NULL, ['Bloqué', 'L\'adresse e-mail n\'est pas valide']],
			'zztest-d@example.org' => [\mail\Email::ERROR_PROVIDER, NULL, ['Bloqué', 'Le service d\'envoi n\'a pas accepté l\'e-mail']],
			'zztest-e@example.org' => [\mail\Email::ERROR_SPAM, '2026-03-14', ['Ouvert', '14/03Le destinataire a signalé l\'e-mail comme indésirable'], ['Ouvert', 'Ouvert le 14/03/2026Le destinataire a signalé l\'e-mail comme indésirable']],
			'zztest-f@example.org' => [\mail\Email::ERROR_SPAM, NULL, ['Reçu', 'Le destinataire a signalé l\'e-mail comme indésirable']],
			'zztest-g@example.org' => [\mail\Email::WAITING, NULL, ['En attente']],
			'zztest-h@example.org' => [\mail\Email::SENDING, NULL, ['En attente']],
			'zztest-i@example.org' => [\mail\Email::SENT, NULL, ['Envoyé']],
			'zztest-j@example.org' => [\mail\Email::DELIVERED, NULL, ['Reçu']],
			'zztest-k@example.org' => [\mail\Email::OPENED, '2026-03-12', ['Ouvert', '12/03'], ['Ouvert', 'Ouvert le 12/03/2026']],
			'zztest-l@example.org' => [\mail\Email::OPENED, '2025-12-02', ['Ouvert', '02/12/2025'], ['Ouvert', 'Ouvert le 02/12/2025']],
		];

		$this->assertEquals([], array_diff(\mail\Email::model()->getPropertyEnum('status'), array_column($outcomes, 0)), 'chaque état d\'un e-mail est joué ici');

		$phone = $desktop = [
			['Refus de consentement ou envoi d\'e-mail désactivé 2'],
			['zztest-refus-un@example.org'],
			['zztest-refus-deux@example.org'],
			['Limite d\'envoi hebdomadaire dépassée 1'],
			['zztest-limite@example.org'],
			['E-mails 12'],
		];

		foreach($outcomes as $to => $outcome) {

			$this->createEmail($eCampaign, $to, $outcome[0], $outcome[1]);

			$phone[] = [$to, ...$outcome[2]];
			$desktop[] = [$to, ...($outcome[3] ?? $outcome[2])];

		}

		$html = $this->getRecord($eCampaign)['html'];

		$this->assertEquals($phone, $this->getRows($this->getPhoneDocument($html)), 'au téléphone, l\'année en cours est tue et l\'état dit seul que l\'e-mail est ouvert');
		$this->assertEquals($desktop, $this->getRows($this->getDesktopDocument($html)), 'au bureau, chaque date entière');

	}

	/** Sans refus ni limite, la liste n'a qu'un groupe : sa tête compterait ce que la fiche dit déjà. */
	public function testACampaignWithoutRefusalHasNoGroup(): void {

		$eCampaign = $this->createCampaign();

		$this->createEmail($eCampaign, 'zztest-a@example.org', \mail\Email::DELIVERED);

		$this->assertEquals([['zztest-a@example.org', 'Reçu']], $this->getRows($this->getPhoneDocument($this->getRecord($eCampaign)['html'])));

	}

	/** Le nombre de destinataires est celui que la campagne visait, et non celui des e-mails partis, que la fiche compte à part. */
	public function testTheRecordTellsWhenAndToHowManyTheCampaignGoes(): void {

		$eCampaign = $this->createCampaign(['scheduled' => 1250, 'sent' => 1234, 'scheduledAt' => '2026-03-12 08:30:00']);
		$expected = ['Date d\'envoi' => '12/03/2026 à 08:30', 'Destinataires' => '1 250'];

		$this->assertEquals($expected, $this->getRecordValues($eCampaign, Campaign::SENT), 'envoyée');
		$this->assertEquals($expected, $this->getRecordValues($eCampaign, Campaign::CONFIRMED), 'programmée');

	}

	/**
	 * Un compteur par issue, tous différents : deux chiffres échangés s'y lisent. Un e-mail signalé indésirable se dit, son
	 * absence ne se dit pas.
	 */
	public function testTheFiguresAreThoseOfTheCampaign(): void {

		$counters = ['scheduled' => 1250, 'sent' => 1234, 'delivered' => 1190, 'opened' => 612, 'failed' => 44];

		$figures = $this->getFigures($this->createCampaign($counters));

		$this->assertEquals(['Envoyés' => '1 234', 'Reçus' => '1 190', 'Ouverts' => '612', 'Bloqués' => '44'], $figures, 'aucun signalement');

		$figures = $this->getFigures($this->createCampaign($counters + ['spam' => 3]));

		$this->assertEquals(['Envoyés' => '1 234', 'Reçus' => '1 190', 'Ouverts' => '612', 'Bloqués' => '44', 'Signalés comme indésirables' => '3'], $figures, 'trois signalements');

		$this->assertEquals([], $this->getFigures($this->createCampaign(), Campaign::CONFIRMED), 'une campagne qui n\'est pas partie n\'a encore rien à compter');

	}

	/**
	 * Les e-mails s'effacent après douze mois, les refus et les destinataires restent sur la campagne : la fiche les dit
	 * encore, et dit pourquoi le reste manque.
	 */
	public function testAnOldCampaignKeepsItsRefusals(): void {

		$to = ['zztest-a@example.org', 'zztest-b@example.org'];

		$document = $this->getPhoneDocument($this->getRecord($this->createCampaign(['to' => [...$to, ...self::REFUSED, ...self::LIMITED], 'consent' => self::REFUSED, 'limited' => self::LIMITED]))['html']);

		$this->assertEquals([
			['Refus de consentement ou envoi d\'e-mail désactivé 2'],
			['zztest-refus-un@example.org'],
			['zztest-refus-deux@example.org'],
			['Limite d\'envoi hebdomadaire dépassée 1'],
			['zztest-limite@example.org'],
		], $this->getRows($document));

		$this->assertEquals('zztest-a@example.org, zztest-b@example.org, zztest-refus-un@example.org, zztest-refus-deux@example.org, zztest-limite@example.org', $this->getPhoneText($document->querySelector('code')), 'les destinataires, d\'un bloc');
		$this->assertTrue(str_contains($this->getPhoneText($document->body), '12 mois'), 'la fiche dit pourquoi les e-mails n\'y sont plus');

		$document = $this->getPhoneDocument($this->getRecord($this->createCampaign(['to' => $to]))['html']);

		$this->assertEquals([[], 'zztest-a@example.org, zztest-b@example.org'], [$this->getRows($document), $this->getPhoneText($document->querySelector('code'))], 'sans refus, aucun tableau vide');

		$document = $this->getPhoneDocument($this->getRecord($this->createCampaign(['to' => $to]), Campaign::CONFIRMED)['html']);

		$this->assertEquals('zztest-a@example.org, zztest-b@example.org', $this->getPhoneText($document->querySelector('code')), 'programmée, elle liste à qui elle partira');
		$this->assertFalse(str_contains($this->getPhoneText($document->body), '12 mois'), 'et n\'annonce aucun effacement');

	}

	/**
	 * Une campagne dont chaque adresse a été écartée n'a jamais eu d'e-mail, dès le jour de l'envoi : la fiche n'annonce pas
	 * un effacement qui n'a pas eu lieu, et ne redit pas des adresses que leurs groupes donnent avec leur raison.
	 */
	public function testACampaignSentToNobodyOnlyTellsWhy(): void {

		$document = $this->getPhoneDocument($this->getRecord($this->createCampaign(['to' => [...self::REFUSED, ...self::LIMITED], 'consent' => self::REFUSED, 'limited' => self::LIMITED, 'failed' => 3]))['html']);

		$this->assertEquals([
			['Refus de consentement ou envoi d\'e-mail désactivé 2'],
			['zztest-refus-un@example.org'],
			['zztest-refus-deux@example.org'],
			['Limite d\'envoi hebdomadaire dépassée 1'],
			['zztest-limite@example.org'],
		], $this->getRows($document));

		$this->assertFalse(str_contains($this->getPhoneText($document->body), '12 mois'), 'aucun e-mail n\'a été effacé');
		$this->assertEquals(1, substr_count($document->body->textContent, 'zztest-limite@example.org'), 'chaque adresse est dite une fois');

	}

	/**
	 * Une campagne programmée se modifie, s'essaie et se supprime ; partie, elle ne peut plus que se dupliquer. Chaque geste
	 * vise la campagne de la fiche.
	 */
	public function testTheStateDecidesOfTheGestures(): void {

		$structure = $this->eStructure['id'];

		$eCampaign = $this->createCampaign();
		$id = (string)$eCampaign['id'];

		$record = $this->getRecord($eCampaign, Campaign::CONFIRMED);

		$this->assertEquals([
			['/selling/campaign:update?id='.$id, NULL],
			['/selling/campaign:doTest', $id],
			['/selling/campaign:create?structure='.$structure.'&source=newsletter&copy='.$id, NULL],
			['/selling/campaign:doDelete', $id],
		], $this->getGestures($record['html']), 'programmée');
		$this->assertEquals([TRUE, FALSE], [str_contains($record['head'], 'Programmée'), str_contains($record['head'], 'Envoyée')], 'son état est à côté du titre');

		$record = $this->getRecord($eCampaign);

		$this->assertEquals([
			['/selling/campaign:create?structure='.$structure.'&source=newsletter&copy='.$id, NULL],
		], $this->getGestures($record['html']), 'envoyée');
		$this->assertEquals([FALSE, TRUE], [str_contains($record['head'], 'Programmée'), str_contains($record['head'], 'Envoyée')], 'son état est à côté du titre');

	}

	/** La pièce jointe s'ouvre tant que la campagne attend ; partie, le fichier n'existe plus et son nom reste. */
	public function testTheAttachmentOpensUntilTheCampaignLeaves(): void {

		// Sans build() : `upload` est posé par le téléversement, que ce test ne rejoue pas
		$eAttachment = new \mail\Attachment([
			'structure' => $this->eStructure,
			'name' => 'Programme.pdf',
			'type' => 'application/pdf',
			'content' => 'Contenu de Programme.pdf',
			'upload' => TRUE
		]);

		\mail\AttachmentLib::create($eAttachment);

		$eCampaign = $this->createCampaign(['attachment' => $eAttachment, 'attachmentName' => 'Programme.pdf']);
		$document = $this->getPhoneDocument($this->getRecord($eCampaign, Campaign::CONFIRMED)['html']);

		$this->assertEquals('Programme.pdf', $this->getPhoneText($document->querySelector('a[href="/selling/campaign:downloadAttachment?id='.$eCampaign['id'].'"]')), 'programmée, elle donne son fichier');

		$document = $this->getPhoneDocument($this->getRecord($this->createCampaign(['attachmentName' => 'Programme.pdf']))['html']);

		$this->assertTrue(str_contains($this->getPhoneText($document->body), 'Programme.pdf'), 'envoyée, elle garde le nom du fichier');
		$this->assertEquals(NULL, $document->querySelector('a[href*="downloadAttachment"]'), 'et ne mène pas à un fichier effacé');

	}

	public function testMarkupInASubjectIsShownAsTyped(): void {

		$subject = '<b>Paniers</b> & œufs';
		$document = $this->getPhoneDocument($this->getRecord($this->createCampaign(['subject' => $subject, 'attachmentName' => '<i>Programme</i>.pdf']))['html']);

		$this->assertTrue(str_contains($this->getPhoneText($document->body), $subject), 'l\'objet');
		$this->assertTrue(str_contains($this->getPhoneText($document->body), '<i>Programme</i>.pdf'), 'le nom de la pièce jointe');

	}

	/**
	 * La tête et le corps que la vue rend sur ce que la page a préparé, sans construire son gabarit. `$status` remplace
	 * l'état lu en base : une campagne programmée ne s'écrit pas (en-tête).
	 *
	 * @return array{head: string, html: string}
	 */
	private function getRecord(Campaign $eCampaign, string $status = Campaign::SENT): array {

		$thrown = $this->replayPage('selling/campaign', 'get', 'GET', $this->getAdmin(), ['id' => (string)$eCampaign['id']]);
		$this->openStructure($this->eStructure);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('la fiche ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$data->e['status'] = $status;

		$view = $this->getView('selling/campaign', 'get');
		$template = new \StructureTemplate();
		$template->setData($data);

		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {
			$html = ob_get_clean();
		}

		return ['head' => $this->getPhoneText($this->getPhoneDocument($template->mainTitle)->body), 'html' => $html];

	}

	/** Les cellules écrites de chaque ligne de la liste des destinataires, la tête d'un groupe comprise. */
	private function getRows(\Dom\HTMLDocument $document): array {

		return array_map(
			fn(\Dom\Element $row) => array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($row->children)), fn(string $text) => $text !== '')),
			iterator_to_array($document->querySelectorAll('tbody > tr'))
		);

	}

	/** Les gestes de la page sur une campagne, chacun avec son adresse et ce qu'il envoie. */
	private function getGestures(string $html): array {

		return array_map(
			fn(\Dom\Element $link) => [$link->getAttribute('href') ?? $link->getAttribute('data-ajax'), $link->getAttribute('post-id')],
			iterator_to_array($this->getPhoneDocument($html)->querySelectorAll('a[href^="/selling/campaign:"], a[data-ajax^="/selling/campaign:"]'))
		);

	}

	/** Le nombre écrit sous chaque intitulé que la fiche peut porter. */
	private function getFigures(Campaign $eCampaign, string $status = Campaign::SENT): array {

		$figures = [];

		foreach($this->getPhoneDocument($this->getRecord($eCampaign, $status)['html'])->querySelectorAll('div') as $node) {

			$label = $this->getPhoneText($node);

			if(in_array($label, ['Envoyés', 'Reçus', 'Ouverts', 'Bloqués', 'Signalés comme indésirables'], TRUE)) {
				$figures[$label] = $this->getPhoneText($node->nextElementSibling);
			}

		}

		return $figures;

	}

	/** Ce que la fiche écrit sous sa date d'envoi et sous son nombre de destinataires. */
	private function getRecordValues(Campaign $eCampaign, string $status): array {

		$values = [];

		foreach($this->getPhoneDocument($this->getRecord($eCampaign, $status)['html'])->querySelectorAll('div') as $node) {

			$label = $this->getPhoneText($node);

			if(in_array($label, ['Date d\'envoi', 'Destinataires'], TRUE)) {
				$values[$label] = $this->getPhoneText($node->nextElementSibling);
			}

		}

		return $values;

	}

	private function createCampaign(array $properties = []): Campaign {

		// Sans build() ni CampaignLib::create() : les refus, les compteurs et l'état d'une campagne partie sont écrits par son
		// envoi, que ce test ne joue pas
		$eCampaign = new Campaign($properties + [
			'structure' => $this->eStructure,
			'source' => Campaign::NEWSLETTER,
			'to' => [],
			'subject' => 'Campagne de test',
			'content' => '<p>Test</p>',
			'scheduled' => count($properties['to'] ?? []),
			'status' => Campaign::SENT,
			'scheduledAt' => \Clock::datetime()
		]);

		Campaign::model()->insert($eCampaign);

		return $eCampaign;

	}

	private function createEmail(Campaign $eCampaign, string $to, string $status, ?string $openedAt = NULL): void {

		// Sans build() : un e-mail s'écrit d'ordinaire par SendLib, et son état vient du service d'envoi
		$eEmail = new \mail\Email([
			'structure' => $this->eStructure,
			'campaign' => $eCampaign,
			'subject' => 'Campagne de test',
			'fromEmail' => 'expediteur@example.org',
			'fromName' => 'Test',
			'to' => $to,
			'hasAttachment' => FALSE,
			'status' => $status,
			'openedAt' => $openedAt
		]);

		\mail\Email::model()->insert($eEmail);

	}

}
?>
