export const preferredInitialAccessMethod = (mode, methods) => {
    return Object.keys(methods || {}).find((method) => methods[method]) || 'pin';
};

export const initialAccessMethodOverlay = (mode, methods) => null;

export const postSuccessAccessMethodOverlay = () => null;
