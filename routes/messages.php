<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Unknown017\Messages\Http\AttachmentController;
use Unknown017\Messages\Http\ConversationController;
use Unknown017\Messages\Http\DirectoryController;
use Unknown017\Messages\Http\MessageController;
use Unknown017\Messages\Http\PrivateResponse;

Route::prefix(config('unknown017-messages.routing.prefix'))
    ->name('unknown017.messages.')
    ->middleware([...config('unknown017-messages.routing.middleware'), PrivateResponse::class])
    ->group(function (): void {
        Route::middleware(array_filter([config('unknown017-messages.routing.read_throttle')]))->group(function (): void {
            Route::get('bootstrap', [DirectoryController::class, 'bootstrap'])->name('bootstrap');
            Route::get('people', [DirectoryController::class, 'people'])->name('people');
            Route::get('search', [DirectoryController::class, 'search'])->name('search');
            Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
            Route::get('conversations/{conversationId}', [ConversationController::class, 'show'])->whereNumber('conversationId')->name('conversations.show');
            Route::get('conversations/{conversationId}/messages', [MessageController::class, 'index'])->whereNumber('conversationId')->name('messages.index');
            Route::get('conversations/{conversationId}/messages/{messageId}', [MessageController::class, 'show'])
                ->whereNumber(['conversationId', 'messageId'])->name('messages.show');
            Route::get('attachments/{attachmentId}', [AttachmentController::class, 'download'])->whereNumber('attachmentId')->name('attachments.download');
            Route::get('attachments/{attachmentId}/preview', [AttachmentController::class, 'preview'])->whereNumber('attachmentId')->name('attachments.preview');
        });

        Route::middleware(array_filter([config('unknown017-messages.routing.send_throttle')]))
            ->post('conversations/{conversationId}/messages', [MessageController::class, 'store'])
            ->whereNumber('conversationId')->name('messages.store');

        Route::middleware(array_filter([config('unknown017-messages.routing.write_throttle')]))->group(function (): void {
            Route::post('conversations/direct', [ConversationController::class, 'direct'])->name('conversations.direct');
            Route::post('conversations/group', [ConversationController::class, 'group'])->name('conversations.group');

            Route::prefix('conversations/{conversationId}')->where(['conversationId' => '[0-9]+'])->group(function (): void {
                Route::patch('/', [ConversationController::class, 'rename'])->name('conversations.rename');
                Route::delete('/', [ConversationController::class, 'archive'])->name('conversations.archive');
                Route::post('members', [ConversationController::class, 'addMembers'])->name('members.store');
                Route::patch('members', [ConversationController::class, 'role'])->name('members.role');
                Route::delete('members', [ConversationController::class, 'removeMember'])->name('members.destroy');
                Route::put('preferences', [ConversationController::class, 'preferences'])->name('conversations.preferences');
                Route::put('receipt', [MessageController::class, 'receipt'])->name('conversations.receipt');
                Route::patch('messages/{messageId}', [MessageController::class, 'edit'])->whereNumber('messageId')->name('messages.edit');
                Route::delete('messages/{messageId}', [MessageController::class, 'delete'])->whereNumber('messageId')->name('messages.destroy');
                Route::put('messages/{messageId}/reaction', [MessageController::class, 'react'])->whereNumber('messageId')->name('messages.reaction');
            });
        });
    });
