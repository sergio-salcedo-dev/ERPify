/**
 * A wire row whose guard admits the absence of `Absent`. The API always sends those members; a body without one
 * is still read, with the adapter's stated default, so one missing presentational member does not fail a page.
 */
export type Tolerant<Row, Absent extends keyof Row> = Omit<Row, Absent> &
  Partial<Pick<Row, Absent>>;
