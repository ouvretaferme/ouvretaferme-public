<?php
namespace structure;

class BetaAmapLib extends BetaAmapCrud {

	public static function getAll(): \Collection {

		return BetaAmap::model()
			->select(BetaAmap::getSelection() + [
				'user' => ['firstName', 'lastName', 'email']
			])
			->sort([
				'id' => SORT_DESC
			])
			->getCollection();

	}

	public static function count(): int {
		return BetaAmap::model()->count();
	}

}
?>
