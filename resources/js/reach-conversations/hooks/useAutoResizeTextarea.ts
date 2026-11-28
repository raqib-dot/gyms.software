import { useLayoutEffect } from 'react';

export const useAutoResizeTextarea = (
    textarea: HTMLTextAreaElement | null,
    value: string,
    maxHeight = 220,
): void => {
    useLayoutEffect(() => {
        if (!textarea) {
            return;
        }

        textarea.style.height = '0px';
        const nextHeight = Math.min(textarea.scrollHeight, maxHeight);
        textarea.style.height = `${Math.max(nextHeight, 88)}px`;
    }, [textarea, value, maxHeight]);
};
