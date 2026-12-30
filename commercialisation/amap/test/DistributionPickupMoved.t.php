<?php
namespace amap;

/**
 * Le bureau change le lieu ou le créneau d'une distribution : les personnes qui y retirent un panier et les
 * producteurs qui y livrent sont prévenus comme d'un changement de jour.
 *
 * Ce qui s'y prouve :
 * 1. le lieu seul, le créneau seul ou les deux préviennent l'adhérent et le producteur, sous un titre qui dit
 *    ce qui change, et l'e-mail écrit le lieu et le créneau d'avant puis ceux de maintenant ;
 * 2. un enregistrement qui laisse le lieu et le créneau tels qu'ils sont ne prévient personne, même quand
 *    le créneau du point est recopié sur la distribution ;
 * 3. sans le oui du bureau, rien ne part, et le changement s'écrit ;
 * 4. le jour et le lieu changés ensemble gardent le titre du changement de jour et disent aussi le lieu, et le
 *    jour seul ne parle d'aucun lieu ;
 * 5. le panneau écoute son formulaire entier, sauf pour une distribution que personne ne retient ;
 * 6. la question se montre dès que le jour, le lieu ou le créneau change, et se cache quand il revient ;
 * 7. des points ouverts à des heures différentes gardent chacun la leur dans l'e-mail ;
 * 8. la personne qui n'a qu'une commande à la boutique lit le même changement ;
 * 9. le créneau d'une distribution annulée ne prévient personne, et le matin même un changement prévient encore ;
 * 10. le créneau changé sur plusieurs distributions écrit une seule fois à chaque personne, avec ses seules
 *     distributions touchées, l'ancien et le nouveau créneau ; une distribution déjà à cette heure, annulée
 *     ou où elle ne retire rien n'y est pas ;
 * 11. des distributions aux créneaux d'avant différents gardent chacune le leur dans cet e-mail ;
 * 12. sans changement ou sans le oui, rien ne part, et une seule distribution touchée se dit comme seule ;
 * 13. une même personne, avec un panier un jour et une commande à la boutique un autre, lit les deux jours
 *     dans un seul e-mail ;
 * 14. le panneau de plusieurs distributions cache la question tant que rien n'est saisi, la montre d'emblée
 *     quand l'enregistrer vide retire un créneau, et ne la pose pas quand personne n'est à prévenir.
 *
 * Lancement : dev/test package=amap file=DistributionPickupMoved
 */
class DistributionPickupMovedTest extends SubscriptionFixtureTest {

	const SCRIPT = LIME_DIRECTORY.'/commercialisation/amap/static/js/distribution.js';

	private array $devSendOnly = [];

	private \structure\Structure $sceneAmap;
	private \shop\Point $scenePoint;

	public function setUp(): void {

		parent::setUp();

		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testThePlaceAloneIsAnnounced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();
		$ePointHall = $this->hall();

		$eDistribution = $this->nth($cDistribution, 3);

		$this->assertEquals(['Distribution::updatedNotified', 2], $this->save($eDistribution, ['point' => $ePointHall['id']]), 'le lieu changé ne prévient pas l\'adhérent et le producteur');

		$eDistributionMoved = $this->prepared($this->nth($cDistribution, 4), ['point' => $ePointHall['id']]);

		foreach($this->mails($eDistributionMoved) as [$title, $text, $html]) {

			$this->assertTrue(preg_match('/change (de|le) lieu/', $title) === 1 and str_contains($title, 'créneau') === FALSE, 'le titre ne dit pas le seul lieu : '.$title);
			$this->assertTrue(str_contains($title, 'jeudi 30 juillet'), 'le titre ne nomme pas la distribution : '.$title);
			$this->assertBeforeAndNow($text, $this->scenePoint['name'], $ePointHall['name']);
			$this->assertBeforeAndNow(\main\MailStructureUi::toText($html), $this->scenePoint['name'], $ePointHall['name']);
			$this->assertFalse(str_contains($text, 'déplace'), 'l\'e-mail parle d\'un changement de jour : '.$text);

		}

	}

	public function testTheHoursAloneAreAnnounced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();

		$this->assertEquals(['Distribution::updatedNotified', 2], $this->save($this->nth($cDistribution, 3), ['slotStart' => '17:00', 'slotEnd' => '18:30']), 'le créneau changé ne prévient pas l\'adhérent et le producteur');

		$eDistributionMoved = $this->prepared($this->nth($cDistribution, 4), ['slotStart' => '17:00', 'slotEnd' => '18:30']);

		foreach($this->mails($eDistributionMoved) as [$title, $text]) {

			$this->assertTrue(preg_match('/change (de|le) créneau/', $title) === 1 and str_contains($title, 'lieu') === FALSE, 'le titre ne dit pas le seul créneau : '.$title);
			$this->assertFalse(str_contains($text, $this->scenePoint['name']), 'le lieu qui reste se donne pour un changement : '.$text);
			$this->assertBeforeAndNow($text, 'de 18:00 à 19:30', 'de 17:00 à 18:30');

		}

		$eDistributionBoth = $this->prepared($this->nth($cDistribution, 5), ['point' => $this->hall()['id'], 'slotStart' => '17:00', 'slotEnd' => '18:30']);

		foreach($this->mails($eDistributionBoth) as [$title]) {
			$this->assertEquals(1, preg_match('/change (de lieu et de|le lieu et le) créneau/', $title), 'le titre ne dit pas le lieu et le créneau : '.$title);
		}

	}

	public function testPointsAtDifferentHoursSayTheirOwn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();
		$eDistribution = $this->nth($cDistribution, 3);

		$ePointHall = $this->hall();

		// Sans `build()`, comme le créneau du point du décor.
		\shop\Point::model()->update($ePointHall, ['slotStart' => '09:00:00', 'slotEnd' => '10:00:00']);

		$this->carry(new \Collection([$eDistribution]), $this->scenePoint, $ePointHall);

		$eDistributionMoved = $this->prepared($eDistribution, ['slotStart' => '17:00', 'slotEnd' => '18:30']);

		foreach($this->mails($eDistributionMoved) as [, $text]) {
			$this->assertBeforeAndNow($text, 'de 09:00 à 10:00', 'de 17:00 à 18:30');
			$this->assertEquals(1, preg_match('/'.preg_quote($this->scenePoint['name'], '/').'[^\n]*de 18:00 à 19:30/', $text), 'un point perd son créneau d\'avant : '.$text);
		}

	}

	public function testAShopOrderWithoutBasketReadsTheChange(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();
		$ePointHall = $this->hall();

		$eDistributionMoved = $this->prepared($this->nth($cDistribution, 3), ['point' => $ePointHall['id']]);
		DistributionLib::fillWithYear(new \Collection([$eDistributionMoved]));

		[, $text, $html] = MailUi::getDistributionMovedMail($this->sceneAmap, $eDistributionMoved, NULL, new \selling\Customer(['firstName' => 'Zoe']), FALSE, basket: FALSE, orders: 1, eDistributionBefore: $eDistributionMoved['eDistributionBefore']);

		$this->assertBeforeAndNow($text, $this->scenePoint['name'], $ePointHall['name']);
		$this->assertBeforeAndNow(\main\MailStructureUi::toText($html), $this->scenePoint['name'], $ePointHall['name']);

	}

	public function testACanceledDateAnnouncesNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();

		$eDistribution = $this->nth($cDistribution, 3);
		$changes = ['slotStart' => '17:00', 'slotEnd' => '18:30'];

		$this->setClock('2026-07-23 08:00:00');

		$this->assertEquals(['Distribution::updatedNotified', 2], $this->save($eDistribution, $changes), 'le matin même, le créneau changé ne prévient pas');

		$eDistributionCanceled = $this->nth($cDistribution, 4);

		$this->cancelAll(new \Collection([$eDistributionCanceled['id'] => $eDistributionCanceled]));

		$this->connect(self::USER);

		$action = $this->executePageAction('amap/distribution:doUpdate', ['id' => $eDistributionCanceled['id'], 'notify' => '1'] + $changes);

		$this->assertEquals('Distribution::updated', new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action), 'le créneau d\'une distribution annulée prévient');

	}

	public function testSeveralDatesWriteOnceToEach(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene(released: [5]);

		// Une est déjà à cette heure, une autre est annulée, la dernière n'est retenue par personne.
		$this->save($this->nth($cDistribution, 2), ['slotStart' => '17:00', 'slotEnd' => '18:30', 'notify' => '0']);

		$eDistributionCanceled = $this->nth($cDistribution, 4);
		$this->cancelAll(new \Collection([$eDistributionCanceled['id'] => $eDistributionCanceled]));

		$c = $this->preparedCollection([$this->nth($cDistribution, 3), $this->nth($cDistribution, 1), $this->nth($cDistribution, 2), $eDistributionCanceled, $this->nth($cDistribution, 5)], ['slotStart' => '17:00', 'slotEnd' => '18:30']);

		$mails = DistributionLib::getSlotCollectionMails($this->sceneAmap, $c);

		$this->assertEquals(2, count($mails), 'l\'adhérent et le producteur ne reçoivent pas chacun un seul e-mail');

		foreach(array_column($mails, 2) as [$title, $text, $html]) {

			$this->assertEquals(1, preg_match('/2 distributions/', $title), 'le titre ne compte pas les deux distributions touchées : '.$title);

			foreach([$text, \main\MailStructureUi::toText($html)] as $content) {

				$content = $this->flatten($content);

				$this->assertBeforeAndNow($content, 'de 18:00 à 19:30', 'de 17:00 à 18:30');
				$this->assertEquals([1, 1, 0, 0, 0], array_map(fn(string $day) => substr_count($content, $day), ['jeudi 9 juillet', 'jeudi 23 juillet', 'jeudi 16 juillet', 'jeudi 30 juillet', 'jeudi 6 août']), 'l\'e-mail ne liste pas les seules distributions touchées : '.$content);
				$this->assertTrue(strpos($content, 'jeudi 9 juillet') < strpos($content, 'jeudi 23 juillet'), 'les distributions ne se suivent pas dans l\'ordre des jours : '.$content);
				$this->assertEquals([1, 1], [substr_count($content, 'de 18:00 à 19:30'), substr_count($content, 'de 17:00 à 18:30')], 'le même changement se répète à chaque distribution : '.$content);

			}

		}

	}

	public function testSeveralDatesKeepTheirOwnFormerHours(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();

		$this->save($this->nth($cDistribution, 2), ['slotStart' => '10:00', 'slotEnd' => '11:00', 'notify' => '0']);

		// Passée après la suivante, la première créée doit se lire en second.
		$this->save($this->nth($cDistribution, 1), ['deliveryDate' => '2026-07-17', 'notify' => '0']);

		$c = $this->preparedCollection([$this->nth($cDistribution, 1), $this->nth($cDistribution, 2)], ['slotStart' => '17:00', 'slotEnd' => '18:30']);

		foreach(array_column(DistributionLib::getSlotCollectionMails($this->sceneAmap, $c), 2) as [, $text]) {

			$text = $this->flatten($text);

			$this->assertEquals(1, preg_match('/jeudi 16 juillet.*Avant.*de 10:00 à 11:00.*Maintenant.*de 17:00 à 18:30.*vendredi 17 juillet.*Avant.*de 18:00 à 19:30.*Maintenant.*de 17:00 à 18:30/s', $text), 'une distribution perd son créneau d\'avant : '.$text);

		}

	}

	public function testSeveralDatesWithoutChangeOrWithoutTheYesWriteToNobody(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();
		$selected = [$this->nth($cDistribution, 1), $this->nth($cDistribution, 2)];

		$this->assertEquals(['Distribution::slotUpdatedCollection', NULL], $this->saveCollection($selected, ['slotStart' => '18:00', 'slotEnd' => '19:30']), 'le créneau du point recopié prévient');
		$this->assertEquals(['Distribution::slotUpdatedCollection', NULL], $this->saveCollection($selected, ['slotStart' => '17:00', 'slotEnd' => '18:30', 'notify' => '0']), 'sans le oui, des e-mails partent');
		$this->assertEquals(['Distribution::slotUpdatedCollectionNotified', 2], $this->saveCollection($selected, ['slotStart' => '', 'slotEnd' => '']), 'le retour au créneau du point ne prévient pas');

		$this->save($this->nth($cDistribution, 1), ['slotStart' => '17:00', 'slotEnd' => '18:30', 'notify' => '0']);

		$c = $this->preparedCollection($selected, ['slotStart' => '17:00', 'slotEnd' => '18:30']);

		foreach(array_column(DistributionLib::getSlotCollectionMails($this->sceneAmap, $c), 2) as [$title]) {
			$this->assertTrue(str_contains($title, 'jeudi 16 juillet') and str_contains($title, 'créneau'), 'une seule distribution touchée ne se nomme pas dans le titre : '.$title);
		}

	}

	public function testABasketAndAShopOrderShareTheirMail(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();

		$c = $this->preparedCollection([$this->nth($cDistribution, 1), $this->nth($cDistribution, 2), $this->nth($cDistribution, 3)], ['slotStart' => '17:00', 'slotEnd' => '18:30']);

		// Le deuxième jour, la même adresse n'a qu'une commande, sous la fiche que la boutique lui a faite, et
		// Zoe, sans panier, commande les deux derniers jours.
		$eCustomer = $this->nth($c, 1)['cCustomerNotified']->first();
		$eCustomerShop = new \selling\Customer(['id' => 1, 'firstName' => 'Lea', 'email' => mb_strtoupper($eCustomer['email'])]);
		$eCustomerZoe = new \selling\Customer(['id' => 2, 'firstName' => 'Zoe', 'email' => 'zztest.zoe@example.org']);

		$this->nth($c, 1)['cCustomerNotified'] = new \Collection();
		$this->nth($c, 1)['cCustomerOrderNotified'] = new \Collection([1 => $eCustomerShop, 2 => $eCustomerZoe]);
		$this->nth($c, 1)['ordersNotified'] = [1 => 1, 2 => 1];

		// Le troisième jour, la commande de Zoe est à une autre fiche de la même adresse.
		$this->nth($c, 2)['cCustomerOrderNotified'] = new \Collection([3 => new \selling\Customer(['id' => 3, 'firstName' => 'Zoe', 'email' => 'ZZTEST.zoe@example.org'])]);
		$this->nth($c, 2)['ordersNotified'] = [3 => 1];

		$titles = [];

		foreach(DistributionLib::getSlotCollectionMails($this->sceneAmap, $c) as [$to, , [$title, $text]]) {
			$titles[mb_strtolower($to)][] = [(int)$title, str_contains($text, HomeUi::urlSpace($this->sceneAmap, 'distribution'))];
		}

		$this->assertEquals([[3, TRUE]], $titles[$eCustomer['email']], 'la personne qui a un panier et une commande ne lit pas ses trois jours dans un seul e-mail');
		$this->assertEquals([[2, FALSE]], $titles['zztest.zoe@example.org'], 'la cliente sans panier ne lit pas ses deux jours, ou reçoit le bouton d\'un espace qui n\'est pas le sien');

	}

	public function testThePanelOfSeveralDatesAsks(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene(released: [5, 6]);

		$getPanel = fn(int ...$positions) => $this->panelCollection(array_map(fn(int $position) => $this->nth($cDistribution, $position), $positions));

		$body = $getPanel(1, 2);

		$this->assertEquals(1, preg_match('/<form(?=[^>]*oninput="AmapDistribution.changeMoved\(this\)")[^>]*>/', $body), 'le formulaire ne montre pas la question à un changement');
		$this->assertEquals(1, preg_match('/<div(?=[^>]*data-moved="")(?=[^>]*class="[^"]*\bhide\b)[^>]*>/', $body), 'la question se montre avant toute saisie');
		$this->assertTrue(str_contains($body, "l'adhérent et le producteur"), 'la question compte deux fois la même personne');

		$this->assertFalse(str_contains($getPanel(5, 6), 'name="notify"'), 'des distributions que personne ne retient proposent de prévenir');

		$eDistributionCanceled = $this->nth($cDistribution, 4);
		$this->cancelAll(new \Collection([$eDistributionCanceled['id'] => $eDistributionCanceled]));

		$this->assertFalse(str_contains($getPanel(4, 5), 'name="notify"'), 'une distribution annulée propose de prévenir ceux qui n\'y sont plus attendus');

		$this->save($this->nth($cDistribution, 2), ['slotStart' => '10:00', 'slotEnd' => '11:00', 'notify' => '0']);

		$body = $getPanel(1, 2);

		$this->assertTrue(str_contains($body, 'name="notify"') and str_contains($body, 'data-moved') === FALSE, 'enregistrer vide retire un créneau sans que la question se montre');

	}

	/** Ouvert vide, le panneau effaçait par un simple « Enregistrer » les créneaux qu'il ne montrait pas. */
	public function testThePanelOfSeveralDatesDoesNotEraseTheirSlots(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();
		$selected = [$this->nth($cDistribution, 1), $this->nth($cDistribution, 2)];

		$getSlots = fn(): array => array_map(function(Distribution $eDistribution): array {
			$eDistribution = DistributionLib::getById($eDistribution['id']);
			return [substr($eDistribution['slotStart'] ?? '', 0, 5), substr($eDistribution['slotEnd'] ?? '', 0, 5)];
		}, $selected);

		$getValues = function() use ($selected): array {
			preg_match_all('/<input(?=[^>]*name="(?:slotStart|slotEnd)")(?=[^>]*value="([^"]*)")[^>]*>/', $this->panelCollection($selected), $matches);
			return array_map(fn(string $value) => substr($value, 0, 5), array_filter($matches[1]));
		};

		$this->assertEquals([], array_values($getValues()), 'sans créneau propre, le panneau en montre un');

		$this->saveCollection($selected, ['slotStart' => '17:00', 'slotEnd' => '18:30', 'notify' => '0']);

		$this->assertEquals(['17:00', '18:30'], array_values($getValues()), 'le panneau ne montre pas le créneau que ces distributions partagent');

		$this->save($this->nth($cDistribution, 2), ['slotStart' => '10:00', 'slotEnd' => '11:00', 'notify' => '0']);

		$this->assertEquals([], array_values($getValues()), 'le panneau montre le créneau d\'une seule des distributions');
		$this->assertEquals([\FailAction::class, 'Distribution::slotStart.several'], $this->executePage('amap/distribution:doUpdateSlotCollection', [
			'ids' => array_map(fn(Distribution $eDistribution) => $eDistribution['id'], $selected),
			'slotStart' => '',
			'slotEnd' => ''
		]), 'un panneau enregistré sans y toucher est accepté');
		$this->assertTrue(AlertUi::getError('Distribution::slotStart.several') !== NULL, 'le refus n\'a pas de message');
		$this->assertEquals([['17:00', '18:30'], ['10:00', '11:00']], $getSlots(), 'un panneau enregistré sans y toucher efface les créneaux des distributions');

		$this->saveCollection($selected, ['slotStart' => '16:00', 'slotEnd' => '17:00', 'notify' => '0']);
		$this->assertEquals([['16:00', '17:00'], ['16:00', '17:00']], $getSlots(), 'un créneau saisi ne remplace pas ceux des distributions');

		$this->saveCollection($selected, ['slotStart' => '', 'slotEnd' => '', 'notify' => '0']);
		$this->assertEquals([['', ''], ['', '']], $getSlots(), 'le créneau partagé, vidé, ne revient pas à celui du point de retrait');

	}

	public function testNothingChangedAnnouncesNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();
		$eDistribution = $this->nth($cDistribution, 3);

		$this->assertEquals(['Distribution::updated', NULL], $this->save($eDistribution, ['point' => $this->scenePoint['id']]), 'le même lieu enregistré prévient');
		$this->assertEquals(['Distribution::updated', NULL], $this->save($eDistribution, ['slotStart' => '18:00', 'slotEnd' => '19:30']), 'le créneau du point recopié sur la distribution prévient');

		$ePointHall = $this->hall();

		$this->assertEquals(['Distribution::updated', NULL], $this->save($eDistribution, ['point' => $ePointHall['id'], 'notify' => '0']), 'sans le oui, des e-mails partent');
		$this->assertEquals([$ePointHall['id']], DistributionLib::getById($eDistribution['id'])['shopDate']['points'], 'sans le oui, le lieu ne s\'écrit pas');

	}

	public function testTheDayAndThePlaceAreAnnouncedTogether(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene();
		$ePointHall = $this->hall();

		$eDistributionBoth = $this->prepared($this->nth($cDistribution, 3), ['deliveryDate' => '2026-07-25', 'point' => $ePointHall['id']]);

		foreach($this->mails($eDistributionBoth) as [$title, $text]) {
			$this->assertTrue(str_contains($title, 'jeudi 23 juillet') and str_contains($title, 'samedi 25 juillet'), 'le titre ne nomme plus les deux jours : '.$title);
			$this->assertBeforeAndNow($text, $this->scenePoint['name'], $ePointHall['name']);
		}

		$eDistributionDay = $this->prepared($this->nth($cDistribution, 4), ['deliveryDate' => '2026-08-01']);

		foreach($this->mails($eDistributionDay) as [, $text]) {
			$this->assertFalse(str_contains($text, $this->scenePoint['name']) or str_contains($text, 'Avant'), 'le jour seul parle du lieu : '.$text);
		}

	}

	public function testThePanelListensToItsWholeForm(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$cDistribution = $this->pickupScene(released: [5]);
		$this->hall();

		$body = $this->panel($this->nth($cDistribution, 3));

		$this->assertEquals(1, preg_match('/<form(?=[^>]*oninput="AmapDistribution.changeMoved\(this\)")[^>]*>/', $body), 'le formulaire ne montre pas la question à un changement');
		$this->assertEquals(1, preg_match('/<div(?=[^>]*data-moved="")(?=[^>]*class="[^"]*\bhide\b)[^>]*>/', $body), 'la question se montre avant tout changement');
		$this->assertTrue(str_contains($body, 'name="point"') and str_contains($body, 'name="slotStart"'), 'témoin : le panneau n\'a ni lieu ni créneau');

		$body = $this->panel($this->nth($cDistribution, 5));

		$this->assertFalse(str_contains($body, 'changeMoved') or str_contains($body, 'name="notify"'), 'une distribution que personne ne retient propose de prévenir');

	}

	public function testTheQuestionFollowsTheFields(): void {

		$this->assertEquals([FALSE], $this->play([]), 'la question se montre sans changement');
		$this->assertEquals([TRUE, FALSE], $this->play([['deliveryDate', '2026-07-25'], ['deliveryDate', '2026-07-23']]), 'la question ne suit pas le jour');
		$this->assertEquals([TRUE, FALSE], $this->play([['point', '2'], ['point', '1']]), 'la question ne suit pas le lieu');
		$this->assertEquals([TRUE, FALSE], $this->play([['slotStart', '17:00'], ['slotStart', '']]), 'la question ne suit pas le début du créneau');
		$this->assertEquals([TRUE, FALSE], $this->play([['slotEnd', '18:30'], ['slotEnd', '']]), 'la question ne suit pas la fin du créneau');

	}

	/** Pour chaque changement, si la question se montre ensuite ; sans changement, si elle se montre à l'ouverture. */
	private function play(array $changes): array {

		$script = 'const document = {delegateEventListener: () => {}, addEventListener: () => {}};'."\n".file_get_contents(self::SCRIPT)."\n".'
const fields = [
	{name: "deliveryDate", type: "date", value: "2026-07-23", defaultValue: "2026-07-23"},
	{name: "point", type: "radio", value: "1", defaultValue: "1", checked: true, defaultChecked: true},
	{name: "point", type: "radio", value: "2", defaultValue: "2", checked: false, defaultChecked: false},
	{name: "slotStart", type: "time", value: "", defaultValue: ""},
	{name: "slotEnd", type: "time", value: "", defaultValue: ""},
	{name: "notify", type: "radio", value: "1", defaultValue: "1", checked: false, defaultChecked: true}
];
let hidden = true;
const group = {classList: {toggle: (name, force) => { hidden = force; }}};
const form = {
	elements: fields,
	qs: (selector, callback) => {
		if(selector !== "[data-moved]") {
			throw new Error(selector);
		}
		callback(group);
	}
};
const shown = [];
const changes = '.json_encode($changes).';
if(changes.length === 0) {
	AmapDistribution.changeMoved(form);
	shown.push(hidden === false);
}
for(const [name, value] of changes) {
	for(const field of fields.filter(field => field.name === name)) {
		if(field.type === "radio") {
			field.checked = (field.value === value);
		} else {
			field.value = value;
		}
	}
	AmapDistribution.changeMoved(form);
	shown.push(hidden === false);
}
console.log(JSON.stringify(shown));
';

		return $this->evalNode($script) ?? [];

	}

	/** Dans ce texte, la valeur d'avant vient sous « Avant » et celle de maintenant sous « Maintenant ». */
	private function assertBeforeAndNow(string $text, string $before, string $now): void {

		$text = $this->flatten($text);

		$positions = [
			strpos($text, 'Avant'),
			strpos($text, $before),
			strpos($text, 'Maintenant'),
			strrpos($text, $now)
		];

		$positionsSorted = $positions;
		sort($positionsSorted);

		$this->assertTrue(in_array(FALSE, $positions, TRUE) === FALSE and $positions === $positionsSorted, 'l\'e-mail ne dit pas « '.$before.' » avant et « '.$now.' » maintenant : '.$text);

	}

	/** Une saison de juin à juillet 2026 au point du décor, de 18:00 à 19:30, et un adhérent qui a une adresse. */
	private function pickupScene(array $released = []): \Collection {

		$this->connect(self::USER);
		$this->setClock('2026-06-01 10:00:00');

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		// Sans `build()` : le décor veut un créneau sur le point, pas le formulaire de ses réglages.
		\shop\Point::model()->update($ePoint, ['slotStart' => '18:00:00', 'slotEnd' => '19:30:00']);

		$this->sceneAmap = $eStructureAmap;
		$this->scenePoint = \shop\PointLib::getById($ePoint['id']);

		$this->carry($cDistribution, $ePoint);

		$kept = [];

		foreach(array_values($cDistribution->getIds()) as $position => $id) {
			if(in_array($position, $released, TRUE) === FALSE) {
				$kept[] = $id;
			}
		}

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Lea', email: 'zztest.lea@example.org'), $eProduct, $ePoint, $cDistribution, $kept);

		return $cDistribution;

	}

	/** Un second point de l'AMAP, ouvert aux mêmes heures que celui du décor. */
	private function hall(): \shop\Point {

		$ePoint = new \shop\Point([
			'structure' => $this->sceneAmap,
			'type' => \shop\Point::PLACE,
			'mode' => NULL,
			'slotStart' => NULL,
			'slotEnd' => NULL
		]);

		$fw = new \FailWatch();

		$ePoint->build(\shop\PointLib::getPropertiesCreate()($ePoint), [
			'name' => 'zzTest Halle '.uniqid(),
			'address' => 'Place du Marché',
			'place' => '69670 Vaugneray'
		]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('point refusé : '.json_encode($fw->get())));

		$this->inStructure($this->sceneAmap, fn() => \shop\PointLib::create($ePoint));

		// Sans `build()`, comme le créneau du point du décor.
		\shop\Point::model()->update($ePoint, ['slotStart' => '18:00:00', 'slotEnd' => '19:30:00']);

		return $ePoint;

	}

	/** Ce que le panneau poste sans changement, sous ces champs changés. */
	private function input(Distribution $eDistribution, array $changes): array {

		$eDistributionRead = DistributionLib::getById($eDistribution['id']);

		return $changes + [
			'id' => $eDistributionRead['id'],
			'deliveryDate' => $eDistributionRead['shopDate']['deliveryDate'],
			'slotStart' => '',
			'slotEnd' => '',
			'notify' => '1'
		];

	}

	/** Enregistre le panneau, et rend le message de la page avec le nombre d'e-mails qu'elle annonce. */
	private function save(Distribution $eDistribution, array $changes): array {

		$this->connect(self::USER);

		$action = $this->executePageAction('amap/distribution:doUpdate', $this->input($eDistribution, $changes));

		if(($action instanceof \ReloadAction) === FALSE) {
			throw new \Exception('enregistrement refusé : '.($action === NULL ? 'aucune action' : get_class($action)));
		}

		return [
			new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action),
			new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)['count'] ?? NULL
		];

	}

	/** La distribution que la page enregistre et passe à `notifyMoved()`, dans l'ordre de la page. */
	private function prepared(Distribution $eDistribution, array $changes): Distribution {

		$input = $this->input($eDistribution, $changes);

		$eDistributionRead = DistributionLib::getById($eDistribution['id']);

		$fw = new \FailWatch();

		$eDistributionRead->build(DistributionLib::getPropertiesUpdate(), $input);

		if(isset($input['point'])) {
			DistributionLib::preparePoint($eDistributionRead, $input['point']);
		}

		DistributionLib::updateDay($eDistributionRead, ConfigurationLib::readByStructure($this->sceneAmap), $input['deliveryDate']);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('changement refusé : '.json_encode($fw->get())));

		DistributionLib::updateShopDate($eDistributionRead);

		return $eDistributionRead;

	}

	/** Enregistre le créneau de ces distributions par la page, et rend son message avec le nombre d'e-mails. */
	private function saveCollection(array $distributions, array $input): array {

		$this->connect(self::USER);

		$action = $this->executePageAction('amap/distribution:doUpdateSlotCollection', $input + [
			'ids' => array_map(fn(Distribution $eDistribution) => $eDistribution['id'], $distributions),
			'notify' => '1'
		]);

		if(($action instanceof \ReloadAction) === FALSE) {
			throw new \Exception('enregistrement refusé : '.($action === NULL ? 'aucune action' : get_class($action)));
		}

		return [
			new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action),
			new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)['count'] ?? NULL
		];

	}

	/** Les distributions que la page enregistre et passe à `notifySlotCollection()`, dans l'ordre de la page. */
	private function preparedCollection(array $distributions, array $input): \Collection {

		$c = DistributionLib::getByIds(array_map(fn(Distribution $eDistribution) => $eDistribution['id'], $distributions));

		$fw = new \FailWatch();

		DistributionLib::prepareSlotCollection($c, $input);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('changement refusé : '.json_encode($fw->get())));

		DistributionLib::updateSlotCollection($c);

		return $c;

	}

	private function panelCollection(array $distributions): string {

		$this->connect(self::USER);

		$data = $this->viewData('amap/distribution:updateSlotCollection', ['ids' => array_map(fn(Distribution $eDistribution) => $eDistribution['id'], $distributions)]);
		$panel = $this->getView('amap/distribution', 'updateSlotCollection');

		return new \ReflectionProperty(\View::class, 'callback')->getValue($panel)->call($panel, $data, new \PanelTemplate())->body;

	}

	/** Les e-mails de cette distribution, celui de l'adhérent puis celui du producteur : titre, texte, HTML. */
	private function mails(Distribution $eDistribution): array {

		$mails = array_column(DistributionLib::getMovedMails(\structure\StructureLib::getById($this->sceneAmap['id']), $eDistribution), 2);

		$this->assertEquals(2, count($mails), 'l\'adhérent et le producteur n\'ont pas chacun leur e-mail');

		return $mails;

	}

	private function panel(Distribution $eDistribution): string {

		$this->connect(self::USER);

		return new DistributionUi()->update($this->viewData('amap/distribution:update', ['id' => $eDistribution['id']])->e)->body;

	}

}
