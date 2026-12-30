<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';

/**
 * Ce que le client lit de la suite, une fois sa carte retirée : il règle lui-même les échéances, et l'e-mail du jour de
 * chacune, qui n'a pas de lien de paiement, lui dit comment (`MailUi::getDueMail()`). Les textes qui annoncent cette suite
 * le disent dans ces mots, qui valent pour un abonné venu de la boutique comme pour celui que le producteur a ajouté, et
 * aucun ne promet « le lien de chaque e-mail » :
 * - l'accord, sur la page de la carte avant l'enregistrement ;
 * - la carte enregistrée, sur la même page ;
 * - l'e-mail du second refus, qui retire la carte, est éprouvé par `CardDebit`, `testCardStoppedMail()`.
 *
 * Lancement : dev/test package=pass file=CardSettleText
 */
class CardSettleTextTest extends PassFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const PROMISE = 'lien de chaque';

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

	}

	public function tearDown(): void {

		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	public function testConsentSaysWhatFollows(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$html = $this->renderCard($ePass);

		$this->assertTrue(str_contains($html, 'En enregistrant cette carte, vous autorisez'), 'témoin : la page de la carte rend l\'accord');
		$this->assertTrue(str_contains($html, 'Vous pouvez retirer la carte à tout moment depuis cette page. Vous réglez alors vous-même les échéances suivantes.'), 'l\'accord dit que le client règle lui-même la suite');
		$this->assertFalse(str_contains($html, self::PROMISE), 'l\'accord ne promet aucun lien');

	}

	public function testSavedCardSaysWhatFollows(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = Payment::model()->select('dueAt')->wherePass($ePass)->wherePosition(1)->get()['dueAt'];

		$this->setClock(date('Y-m-d', strtotime($dueAt.' - 1 day')).' 18:00:00');

		$fw = new \FailWatch();
		$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), 'seti_carte'.$ePass['id']));
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$html = $this->renderCard($ePass);

		$this->assertTrue(str_contains($html, 'Votre carte règle vos échéances'), 'témoin : la page rend la carte enregistrée');
		$this->assertTrue(str_contains($html, 'Une fois la carte retirée, vous réglez vous-même les échéances suivantes.'), 'la carte enregistrée dit que le client règle lui-même la suite');
		$this->assertFalse(str_contains($html, self::PROMISE), 'la carte enregistrée ne promet aucun lien');

	}

	// La page de la carte, rendue pour le client
	private function renderCard(Pass $ePass): string {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser());

		try {
			return $this->runOpen(fn() => $this->renderView('pass/card', '/commande/{id}/carte', ['id' => (string)$ePass['sale']['id']])[1]);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

}
?>
