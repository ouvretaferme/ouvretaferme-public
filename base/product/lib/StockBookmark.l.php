<?php
namespace product;

class StockBookmarkLib extends StockBookmarkCrud {

	public static function deleteByProduct(Product $eProduct): void {

		$eProduct->expects(['structure']);

		StockBookmark::model()
			->whereStructure($eProduct['structure'])
			->whereProduct($eProduct)
			->delete();

	}

	public static function deleteByVariety(\plant\Variety $eVariety): void {

		$eVariety->expects(['structure']);

		StockBookmark::model()
			->whereStructure($eVariety['structure'])
			->whereVariety($eVariety)
			->delete();

	}

}
?>
