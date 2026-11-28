<?php

namespace App\Services;

use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\Message\IMessagePart;

class ReachInboundMessageClassifier
{
    public function classify(IMessage $message, array $sesVerdicts = []): array
    {
        $spamVerdict = strtoupper(trim((string) data_get($sesVerdicts, 'spam', '')));
        $virusVerdict = strtoupper(trim((string) data_get($sesVerdicts, 'virus', '')));

        if ($spamVerdict === 'FAIL') {
            return [
                'kind' => 'message',
                'event_type' => 'spam_fail',
                'folder' => 'junk',
                'category' => 'Spam',
            ];
        }

        if ($virusVerdict === 'FAIL') {
            return ['kind' => 'blocked', 'event_type' => 'virus_fail'];
        }

        $autoSubmitted = strtolower(trim((string) $message->getHeaderValue('Auto-Submitted', '')));
        if (in_array($autoSubmitted, ['auto-replied', 'auto-generated'], true)) {
            return ['kind' => 'event', 'event_type' => str_replace('-', '_', $autoSubmitted)];
        }

        $returnPath = trim((string) $message->getHeaderValue('Return-Path', ''));
        if ($returnPath === '<>') {
            return ['kind' => 'event', 'event_type' => 'bounce'];
        }

        $from = strtolower(trim((string) $message->getHeaderValue('From', '')));
        if (preg_match('/(^|[<\\s])mailer-daemon@/i', $from)) {
            return ['kind' => 'event', 'event_type' => 'bounce'];
        }

        $contentType = strtolower(trim((string) $message->getContentType()));
        $reportType = strtolower(trim((string) $message->getHeaderParameter('Content-Type', 'report-type', '')));
        if ($contentType === 'multipart/report' && in_array($reportType, ['delivery-status', 'disposition-notification', 'feedback-report'], true)) {
            return ['kind' => 'event', 'event_type' => match ($reportType) {
                'delivery-status' => 'delivery_status',
                'feedback-report' => 'complaint',
                default => 'disposition_notification',
            }];
        }

        foreach ($message->getAllAttachmentParts() as $part) {
            if (! $part instanceof IMessagePart) {
                continue;
            }

            $partType = strtolower(trim((string) $part->getContentType('')));
            if ($partType === 'message/delivery-status') {
                return ['kind' => 'event', 'event_type' => 'delivery_status'];
            }

            if ($partType === 'message/disposition-notification') {
                return ['kind' => 'event', 'event_type' => 'disposition_notification'];
            }

            if ($partType === 'message/feedback-report') {
                return ['kind' => 'event', 'event_type' => 'complaint'];
            }
        }

        return ['kind' => 'message', 'event_type' => null];
    }
}
