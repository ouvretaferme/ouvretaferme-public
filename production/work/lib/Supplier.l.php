<?php
namespace work;

class SupplierLib extends SupplierCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return self::getPropertiesCreate();
	}

	public static function getFromQuery(string $query, \structure\Structure $eStructure, ?array $properties = []): \Collection {

		if($query !== '') {
			Supplier::model()->whereName('LIKE', '%'.$query.'%');
		}

		return Supplier::model()
			->select($properties ?: Supplier::getSelection())
			->whereStructure($eStructure)
			->getCollection()
			->sort('name', natural: TRUE);

	}

	public static function getByStructure(\structure\Structure $eStructure, \Search $search = new \Search()): \Collection {

		if($search->get('name')) {
			Supplier::model()->whereName('LIKE', '%'.$search->get('name').'%');
		}

		return Supplier::model()
			->select(Supplier::getSelection())
			->whereStructure($eStructure)
			->getCollection()
			->sort('name', natural: TRUE);

	}

	public static function delete(Supplier $e): void {

		$e->expects(['id', 'structure']);

		// L'usage se lit en lecture verrouillante dans la transaction qui supprime : une variété rattachée entre la
		// lecture et l'écriture garderait un fournisseur supprimé (décidé le 2026-12-18). Les deux colonnes n'ont pas
		// d'index : la lecture tient les variétés de la structure le temps de la suppression, un geste rare.
		Supplier::model()->beginTransaction();

		if(
			\plant\Variety::model()
				->whereSupplierSeed($e)
				->option('for-update')
				->exists() or
			\plant\Variety::model()
				->whereSupplierPlant($e)
				->option('for-update')
				->exists()
		) {
			Supplier::model()->commit();
			Supplier::fail('deleteUsed');
			return;
		}

		parent::delete($e);

		Supplier::model()->commit();

	}

}
?>
