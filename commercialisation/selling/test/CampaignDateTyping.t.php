<?php
namespace selling;

/**
 * La limite d'envoi de la semaine se relit pendant que la date d'envoi d'une campagne se tape
 * (`SellingCampaign.changeScheduledAt()`, commercialisation/selling/static/js/campaign.js). Le navigateur signale
 * chaque chiffre : une date effacée ou une année à moitié tapée ne demande rien au serveur, une date entière demande
 * la limite de sa semaine.
 *
 * Le geste est celui que porte le champ rendu par le produit (`CampaignUi::p()`), joué dans node sur le script du
 * produit, la requête doublée par un relevé. L'affichage s'éprouve dans Chrome.
 *
 * Lancement : dev/test package=selling file=CampaignDateTyping
 */
class CampaignDateTypingTest extends \Test {

	public function testOnlyACompleteDateAsksForTheLimit(): void {

		$gesture = $this->getGesture();

		if($this->assertTrue($gesture !== NULL, 'le champ de la date d\'envoi porte un geste à la frappe') === FALSE) {
			return;
		}

		$this->assertEquals([], $this->play($gesture, ['']), 'une date effacée ne demande rien');
		$this->assertEquals([], $this->play($gesture, ['0002-12-28T12:00', '0020-12-28T12:00', '0202-12-28T12:00']), 'une année à moitié tapée ne demande rien');

		$this->assertEquals([
			['url' => '/selling/campaign:getLimits', 'id' => \structure\FixtureLib::F1, 'date' => '2026-12-28T12:00'],
			['url' => '/selling/campaign:getLimits', 'id' => \structure\FixtureLib::F1, 'date' => '2027-01-04T10:00'],
		], $this->play($gesture, ['2026-12-28T12:00', '', '0002-01-04T10:00', '2027-01-04T10:00']), 'chaque date entière demande la limite de sa semaine, même après une date effacée');

	}

	private function getGesture(): ?string {

		$eCampaign = new Campaign([
			'structure' => new \structure\Structure(['id' => \structure\FixtureLib::F1]),
			'source' => Campaign::NEWSLETTER,
		]);

		return (CampaignUi::p('scheduledAt')->attributes)(new \util\FormUi(), $eCampaign)['oninput'] ?? NULL;

	}

	/**
	 * Les demandes qui partent quand le champ prend chacune des valeurs, dans l'ordre.
	 */
	private function play(string $gesture, array $values): ?array {

		$script = file_get_contents(LIME_DIRECTORY.'/commercialisation/selling/static/js/campaign.js');

		return $this->evalNode('
			const sent = [];
			const document = {delegateEventListener: () => {}};
			const Ajax = {Query: class {
				latest() { return this; }
				url(url) { this.to = url; return this; }
				method() { return this; }
				body(body) { this.values = body; return this; }
				fetch() { sent.push({url: this.to, id: this.values.id, date: this.values.date}); return new Promise(() => {}); }
			}};
			'.$script.'
			const gesture = new Function("SellingCampaign", '.json_encode($gesture).');
			for(const value of '.json_encode($values).') {
				gesture.call({value: value}, SellingCampaign);
			}
			console.log(JSON.stringify(sent));
		');

	}

}
?>
