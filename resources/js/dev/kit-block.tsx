import * as React from 'react';

import { cn } from '@/lib/utils';

type BlockProps = {
    /** Canvas size: the FigCraft block PNG. */
    size: [number, number];
    /** Y of the block's matrix board (below the doc header). */
    top: number;
    /** Component-set fill (the stage token). */
    fill?: string;
    cols?: string[];
    /** Column origins in the reference (FigCraft measures text a little wider than the browser, so widths are pinned to its grid). */
    colX?: number[];
    rows?: string[];
    cell: (row: number, col: number) => React.ReactNode;
    /** Matrix cells are laid out like the FigCraft grid: 32 column gap, 28 row gap, 28 padding. */
    title: string;
};

const label = 'absolute text-xs leading-[18px] font-bold text-[#6B7280]';

/** One FigCraft component-set block: variant grid, column and row labels, dashed set outline. */
export function Block({ size, top, fill = '#FDF9F6', cols = [], colX, rows = [], cell, title }: BlockProps) {
    const nCols = Math.max(cols.length, 1);
    const nRows = Math.max(rows.length, 1);

    return (
        <div className="fixed top-0 left-0 overflow-hidden bg-white font-sans" style={{ width: size[0], height: size[1] }}>
            <h1 className="absolute top-0 left-0 text-2xl font-bold text-[#111827]">{title}</h1>
            <div
                className="absolute grid w-max gap-x-8 gap-y-7 rounded-[5px] border border-transparent p-7"
                style={{ left: 170, top: top + 36, background: fill, gridTemplateColumns: colX ? [...colX.slice(0, -1).map((x, i) => `${colX[i + 1] - x - 32}px`), 'auto'].join(' ') : `repeat(${nCols}, auto)` }}
            >
                <svg className="pointer-events-none absolute -top-px -left-px h-[calc(100%+2px)] w-[calc(100%+2px)] overflow-visible" aria-hidden="true">
                    <rect x=".5" y=".5" rx="4.5" style={{ width: 'calc(100% - 1px)', height: 'calc(100% - 1px)' }} fill="none" stroke="#9747FF" strokeDasharray="10 5" />
                </svg>
                {Array.from({ length: nRows * nCols }, (_, i) => {
                    const r = Math.floor(i / nCols);
                    const c = i % nCols;
                    return (
                        <div key={i} className="relative flex items-center">
                            {r === 0 && cols[c] && (
                                <span className={label} style={{ top: -57 }}>
                                    {cols[c]}
                                </span>
                            )}
                            {c === 0 && rows[r] && (
                                <span className={label} style={{ left: -199, width: 154 }}>
                                    {rows[r]}
                                </span>
                            )}
                            {cell(r, c)}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

/** Table column state names to the data-force value the pseudo-class variants answer to (see app.css). */
export const forceOf = (state: string) => ({ Hover: 'hover', Pressed: 'active', Focus: 'focus' })[state];

/** Shows the component's own :hover / :active / :focus-visible styles without a pointer. */
export function Forced({ state, className, children }: { state: string; className?: string; children: React.ReactNode }) {
    return (
        <div className={cn('contents', className)} data-force={forceOf(state)}>
            {children}
        </div>
    );
}
