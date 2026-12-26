/**
 * A wire row whose guard proves more than the contract states: `To` holds the members it narrows. `Stated` is what
 * the contract is expected to say of them, so one the API renames, retypes or makes nullable stops matching it and
 * the adapter stops compiling, instead of the intersection hiding the change.
 */
export type Narrowed<Row extends Stated, Stated, To extends Partial<Stated>> = Row & To;
