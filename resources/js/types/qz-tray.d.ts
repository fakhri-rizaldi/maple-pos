// qz-tray ships no types; only the API used by lib/printer.ts.
declare module 'qz-tray' {
    type Resolver = (resolve: (v?: string) => void, reject: (e?: unknown) => void) => void;
    const qz: {
        websocket: { connect(options?: { host?: string[]; port?: { secure: number[]; insecure: number[]; portIndex: number } }): Promise<void>; isActive(): boolean };
        printers: { getDefault(): Promise<string | null>; find(): Promise<string[]> };
        configs: { create(printer: string, options?: Record<string, unknown>): object };
        print(config: object, data: string[]): Promise<void>;
        security: {
            setCertificatePromise(fn: Resolver): void;
            setSignatureAlgorithm(algorithm: 'SHA512'): void;
            setSignaturePromise(fn: (toSign: string) => Resolver): void;
        };
    };
    export default qz;
}
