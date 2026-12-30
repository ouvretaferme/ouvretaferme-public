class CatalogOffer {

	static toggleSelection(target, batch = '#batch-catalog') {

		CheckboxField.all(target.firstParent('table'), target.checked, '[name^="batch[]"]');

		this.changeSelection(batch);

	}

	static toggleCatalog(target, batch) {

		CheckboxField.all(qs('[data-batch="'+ batch +'"]'), target.checked, '[name^="batch[]"]');

		this.changeSelection(batch);

	}

	static changeSelection(batch = '#batch-catalog') {

		return Batch.changeSelection(batch, null);

	}

}
