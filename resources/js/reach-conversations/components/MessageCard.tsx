import React, { memo } from 'react';
import { CalendarClock, Download, Paperclip } from 'lucide-react';
import type { ConversationMessage } from '../types';
import { cn, formatAddress, formatAddressList, formatFileSize, formatLongTimestamp, getInitials } from '../utils';
import { MessageBody } from './MessageBody';

interface MessageCardProps {
    message: ConversationMessage;
}

export const MessageCard = memo(function MessageCard({
    message,
}: MessageCardProps): JSX.Element {
    const isOutbound = message.direction === 'outbound';
    const isEvent = message.kind === 'event';

    return (
        <article
            className={cn(
                'flex w-full gap-3',
                isOutbound ? 'justify-end' : 'justify-start',
            )}
            aria-label={`${message.direction} message`}
        >
            {!isOutbound && !isEvent && (
                <div className="hidden h-9 w-9 flex-none items-center justify-center rounded-xl bg-neutral-100 text-xs font-semibold text-neutral-600 sm:flex dark:bg-neutral-800 dark:text-neutral-300">
                    {getInitials(message.senderName)}
                </div>
            )}

            <div
                className={cn(
                    'max-w-3xl rounded-2xl border px-4 py-4 sm:px-5',
                    isEvent
                        ? 'border-violet-200 bg-violet-50/80 dark:border-violet-500/20 dark:bg-violet-500/10'
                        : isOutbound
                            ? 'border-primary-200 bg-primary-50 dark:border-primary-500/20 dark:bg-primary-500/10'
                            : 'border-neutral-200 bg-white dark:border-neutral-800 dark:bg-neutral-900',
                )}
            >
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <span className="text-sm font-semibold text-neutral-900 dark:text-white">
                        {message.senderName}
                    </span>
                    <span className="text-xs text-neutral-400 dark:text-neutral-500">
                        {message.senderEmail}
                    </span>
                    <span className="inline-flex items-center gap-1 text-xs text-neutral-400 dark:text-neutral-500">
                        <CalendarClock className="h-3.5 w-3.5" />
                        {formatLongTimestamp(message.timestamp)}
                    </span>
                </div>

                <div className="mt-3 grid gap-1.5 rounded-xl bg-neutral-50/80 p-3 text-sm dark:bg-neutral-950/80">
                    <div className="grid gap-1 sm:grid-cols-[3rem_minmax(0,1fr)]">
                        <span className="text-[11px] font-semibold uppercase tracking-wide text-neutral-400 dark:text-neutral-500">
                            From
                        </span>
                        <span className="break-words text-neutral-700 dark:text-neutral-300">
                            {formatAddress({
                                name: message.senderName,
                                email: message.senderEmail || '',
                            })}
                        </span>
                    </div>

                    <div className="grid gap-1 sm:grid-cols-[3rem_minmax(0,1fr)]">
                        <span className="text-[11px] font-semibold uppercase tracking-wide text-neutral-400 dark:text-neutral-500">
                            To
                        </span>
                        <span className="break-words text-neutral-700 dark:text-neutral-300">
                            {formatAddressList(message.toAddresses)}
                        </span>
                    </div>
                </div>

                {message.subject && (
                    <p className="mt-3 text-sm font-medium text-neutral-700 dark:text-neutral-200">
                        {message.subject}
                    </p>
                )}

                <MessageBody htmlBody={message.htmlBody} body={message.body} />

                {message.attachments.length > 0 && (
                    <div className="mt-4 flex flex-wrap gap-2">
                        {message.attachments.map((attachment) => (
                            <a
                                key={attachment.id}
                                href={attachment.downloadUrl || '#'}
                                className={cn(
                                    'inline-flex items-center gap-2 rounded-lg border px-3 py-2 text-xs font-medium transition',
                                    attachment.downloadUrl
                                        ? 'border-neutral-200 bg-neutral-50 text-neutral-700 hover:border-neutral-300 hover:bg-neutral-100 dark:border-neutral-700 dark:bg-neutral-950 dark:text-neutral-200 dark:hover:border-neutral-600 dark:hover:bg-neutral-800'
                                        : 'pointer-events-none border-neutral-200 bg-neutral-50 text-neutral-400 dark:border-neutral-700 dark:bg-neutral-950 dark:text-neutral-500',
                                )}
                            >
                                <Paperclip className="h-3.5 w-3.5" />
                                <span className="max-w-[11rem] truncate">{attachment.filename}</span>
                                <span className="text-neutral-400 dark:text-neutral-500">{formatFileSize(attachment.size)}</span>
                                <Download className="h-3.5 w-3.5" />
                            </a>
                        ))}
                    </div>
                )}
            </div>
        </article>
    );
});
