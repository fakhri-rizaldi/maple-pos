type Num = number | string | null | undefined;

/** Form value for a saved number: 0 shows as empty so the placeholder (the default) is visible. */
export const blankZero = (v: Num): string => (v === null || v === undefined || v === '' || v === 0 || v === '0' ? '' : String(v));

/** Submit value: an empty optional field falls back to its default. */
export const orDefault = <D extends number>(v: Num, d: D): number | string => (v === '' || v === null || v === undefined ? d : v);
