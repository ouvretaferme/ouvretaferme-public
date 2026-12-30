<?php
namespace series;

/**
 * Une variété retirée des cultures d'une série reste celle de ses interventions, qui gardent leur variété quand la
 * culture en change (`CultivationLib::update()` ne remplace que les parts) : sa suppression est refusée tant qu'une
 * intervention ou une répétition la porte, comme quand une part de culture la porte. Une variété que plus rien ne porte
 * se supprime avec le produit de stock retenu pour ses récoltes (`product\StockBookmark`).
 *
 * Lancement : dev/test package=series file=VarietyDeleteUsed
 */
class VarietyDeleteUsedTest extends SeriesFixtureTest {

	/** Un produit qui n'existe dans aucune structure : le favori ne le relit pas, seule sa ligne compte. */
	const PRODUCT = 2000999991;

	public function testVarietyOfATaskIsNotDeleted(): void {

		if(($this->requireMember() and $this->requireAction(ACTION_PLANTATION)) === FALSE) {
			return;
		}

		$eVariety = $this->createVariety();
		$eTask = $this->createTask();

		// Sans build() : le cas veut l'état qu'une culture laisse quand elle change de variétés, une intervention sur une
		// variété qu'aucune part ne porte plus, que l'écran ne pose pas d'un seul geste
		Task::model()->update($eTask, ['variety' => $eVariety]);

		$fw = new \FailWatch();

		\plant\VarietyLib::delete($eVariety);

		$this->assertTrue($fw->has('Variety::deleteUsed'), 'la suppression est refusée');
		$this->assertTrue(\plant\Variety::model()->whereId($eVariety['id'])->exists(), 'la variété reste');

	}

	public function testVarietyWithBookmarkOnlyIsDeleted(): void {

		$eVariety = $this->createVariety();

		$eStockBookmark = new \product\StockBookmark([
			'structure' => $this->eStructure,
			'product' => new \product\Product(['id' => self::PRODUCT]),
			'plant' => $eVariety['plant'],
			'unit' => \product\StockBookmark::KG,
			'variety' => $eVariety,
		]);

		// Sans Lib : `StockLib::remember()` le pose depuis une intervention, que le cas ne veut pas
		\product\StockBookmark::model()->insert($eStockBookmark);

		$fw = new \FailWatch();

		\plant\VarietyLib::delete($eVariety);

		$this->assertTrue($fw->ok(), 'la variété que rien ne porte se supprime');
		$this->assertFalse(\plant\Variety::model()->whereId($eVariety['id'])->exists(), 'la variété est supprimée');
		$this->assertEquals(0, \product\StockBookmark::model()->whereStructure($this->eStructure)->whereVariety($eVariety)->count(), 'son favori de stock aussi');

	}

}
?>
