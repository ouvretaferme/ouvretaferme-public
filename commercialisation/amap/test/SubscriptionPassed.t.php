<?php
namespace amap;

/**
 * Les dates passées d'une souscription, sur la fiche de l'adhérent et sur celle du producteur.
 *
 * Ce qui s'y prouve :
 * 1. « Mes distributions » commence par la prochaine date, et les dates passées suivent sous « Passées »,
 *    le mot des « Distributions passées » de la carte (décidé le 2026-12-08), repliées et avec leur compte :
 *    une saison entamée s'ouvrait sur ce qui est déjà distribué ;
 * 2. sans date à venir, elles se montrent d'office ;
 * 3. sans date passée, la liste n'a pas de groupe ;
 * 4. l'adhérent ne lit jamais « Livrée », que l'écran ne peut pas savoir ;
 * 5. le calendrier du producteur garde la même date, neutre, sans le mot de l'adhérent.
 *
 * Décor : `SubscriptionFixtureTest`, la saison de huit semaines, l'horloge posée au lendemain d'une date.
 *
 * Lancement : dev/test package=amap file=SubscriptionPassed
 */
class SubscriptionPassedTest extends SubscriptionFixtureTest {

	public function testThePassedDatesFollowTheComingOnes(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->passedScene();

		// Le jour même, la distribution est encore à venir.
		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 0)).' 23:00:00');

		$this->assertEquals([$this->titles($cDistribution, 0, 8), [NULL, []]], $this->groupOf($eSubscription), 'une liste sans date passée porte un groupe');

		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 1)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		[$coming, $passed] = $this->groupOf($eSubscription);

		$this->assertEquals($this->titles($cDistribution, 2, 6), $coming, 'la liste ne commence pas par la prochaine date');
		$this->assertEquals(['Passées 2', array_map(fn(string $title) => $title.' repliée', $this->titles($cDistribution, 0, 2))], $passed, 'les dates passées ne se replient pas sous leur groupe, avec leur compte');

		// L'horloge passe la dernière date : la liste n'a plus que des dates passées.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 7)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->assertEquals([[], ['Passées 8', $this->titles($cDistribution, 0, 8)]], $this->groupOf($eSubscription), 'une souscription finie replie les seules dates qu\'elle a');

	}

	public function testThePassedDateIsNeutralForTheProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->passedScene();

		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 0)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->assertFalse(str_contains($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), FALSE), 'Livrée'), '« Livrée » revient dans « Mes distributions »');

		$this->connect($this->userProducer);

		$html = $this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), TRUE);

		$this->assertEquals(
			[$this->dayOf($cDistribution, 0).' muted', $this->dayOf($cDistribution, 1).' held'],
			array_slice($this->recordDays($html), 0, 2),
			'le calendrier du producteur ne distingue pas la date passée de la suivante'
		);
		$this->assertFalse(str_contains($html, 'Passées'), 'le groupe de l\'adhérent passe sur la fiche du producteur');

	}

	/** Le geste a sa colonne, et le texte d'une date qui n'en a pas la prend, plutôt que de se replier à côté d'un vide. */
	public function testADateWithoutGestureTakesItsColumn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eSubscription, $cDistribution] = $this->passedScene();

		// Une date passée n'a plus de geste, les suivantes ont encore le leur.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 0)))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$document = \Dom\HTMLDocument::createFromString($this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), FALSE), LIBXML_NOERROR);
		$counts = [0, 0];

		foreach($document->querySelectorAll('.amap-subscription-distributions > .util-table-row') as $row) {

			$gesture = ($row->querySelector('.btn') !== NULL);
			$counts[(int)$gesture]++;

			$this->assertEquals([$gesture ? 4 : 3, $gesture ? 0 : 1], [$row->childElementCount, $row->querySelectorAll('.amap-subscription-distribution-wide')->length], 'une date '.($gesture ? 'avec' : 'sans').' geste n\'a pas ses colonnes');

		}

		$this->assertTrue(min($counts) > 0, 'témoin : toutes les dates ont un geste, ou aucune');

	}

	/** @return array{Subscription, \Collection} une souscription qui prend les huit dates, lue par son adhérente */
	private function passedScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		return [$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Inès'), $eProduct, $ePoint, $cDistribution), $cDistribution];

	}

	/**
	 * Les dates de « Mes distributions » avant le groupe, puis le groupe : sa tête et ses dates, « repliée » quand
	 * le rang ne se montre pas.
	 *
	 * @return array{list<string>, array{?string, list<string>}}
	 */
	private function groupOf(Subscription $eSubscription): array {

		$html = $this->subscriptionRecord(SubscriptionLib::getById($eSubscription['id']), FALSE);
		$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);

		$coming = [];
		$head = NULL;
		$passed = [];

		foreach($document->querySelector('.amap-subscription-distributions')->children as $row) {

			if($row->classList->contains('util-table-group')) {
				$head = trim(preg_replace('/\s+/u', ' ', $row->textContent));
			} else if($row->classList->contains('util-table-row')) {

				$title = trim($row->querySelector('.amap-subscription-distribution-date')->textContent).($row->classList->contains('hide') ? ' repliée' : '');

				if($row->classList->contains('util-table-group-sub')) {
					$passed[] = $title;
				} else {
					$coming[] = $title;
				}

			}

		}

		return [$coming, [$head, $passed]];

	}

	/** Le titre de `$count` dates à partir de la date `$from`, comme la liste les écrit. */
	private function titles(\Collection $cDistribution, int $from, int $count): array {

		// Le jour et son année se posent comme sur la fiche, à l'heure du test.
		DistributionLib::fillWithYear($cDistribution);

		return array_map(fn(int $position) => strip_tags(DistributionUi::getDistributionTitle($this->nth($cDistribution, $position))), range($from, $from + $count - 1));

	}

	private function dayOf(\Collection $cDistribution, int $position): int {
		return (int)substr($this->getDeliveryDate($this->nth($cDistribution, $position)), 8, 2);
	}

}
