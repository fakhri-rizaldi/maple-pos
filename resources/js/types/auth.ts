export type User = {
    id: number;
    name: string;
    username: string;
    avatar?: string;
    role: string | null;
    permissions: string[];
    [key: string]: unknown;
};

export type Auth = {
    user: User;
};
