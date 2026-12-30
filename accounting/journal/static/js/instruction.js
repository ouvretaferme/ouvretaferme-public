new Lime.Instruction('journal')
	.register('addOperation', function(index, column, tabs) {

		if(Operation.addColumn(index, column, tabs) === false) {
			return;
		}

		Operation.showOrHideDeleteOperation();
		Operation.preFillNewOperation(index);
		OperationAmount.fillRemainder(index);

	});
