<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use TeamKrope\InnerThreads\Http\AttachmentController;
use TeamKrope\InnerThreads\Http\ConversationController;
use TeamKrope\InnerThreads\Http\DirectoryController;
use TeamKrope\InnerThreads\Http\LinkPreviewController;
use TeamKrope\InnerThreads\Http\MessageController;
use TeamKrope\InnerThreads\Http\PrivateResponse;
use TeamKrope\InnerThreads\Http\ProfileController;

Route::prefix(config('inner-threads.routing.prefix'))
    ->name('inner-threads.')
    ->middleware([...config('inner-threads.routing.middleware'), PrivateResponse::class])
    ->group(function (): void {
        Route::middleware(array_filter([config('inner-threads.routing.read_throttle')]))->group(function (): void {
            Route::get('bootstrap', [DirectoryController::class, 'bootstrap'])->name('bootstrap');
            Route::get('profile/photo/{key}', [ProfileController::class, 'showPhoto'])
                ->whereUuid('key')->name('profile.photo.show');
            Route::get('people', [DirectoryController::class, 'people'])->name('people');
            Route::get('search', [DirectoryController::class, 'search'])->name('search');
            Route::get('starred-messages', [MessageController::class, 'starred'])->name('messages.starred');
            Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
            Route::get('conversations/direct', [ConversationController::class, 'existingDirect'])->name('conversations.direct.show');
            Route::get('conversations/{conversationId}', [ConversationController::class, 'show'])->whereNumber('conversationId')->name('conversations.show');
            Route::get('conversations/{conversationId}/photo/{key}', [ConversationController::class, 'showPhoto'])
                ->whereNumber('conversationId')->whereUuid('key')->name('conversations.photo.show');
            Route::get('conversations/{conversationId}/messages', [MessageController::class, 'index'])->whereNumber('conversationId')->name('messages.index');
            Route::get('conversations/{conversationId}/messages/{messageId}', [MessageController::class, 'show'])
                ->whereNumber(['conversationId', 'messageId'])->name('messages.show');
            Route::get('conversations/{conversationId}/messages/{messageId}/receipts', [MessageController::class, 'receiptDetails'])
                ->whereNumber(['conversationId', 'messageId'])->name('messages.receipts');
            Route::get('conversations/{conversationId}/messages/{messageId}/reactions', [MessageController::class, 'reactionDetails'])
                ->whereNumber(['conversationId', 'messageId'])->name('messages.reactions');
            Route::get('attachments/{attachmentId}', [AttachmentController::class, 'download'])->whereNumber('attachmentId')->name('attachments.download');
            Route::get('attachments/{attachmentId}/preview', [AttachmentController::class, 'preview'])->whereNumber('attachmentId')->name('attachments.preview');
            Route::get('conversations/{conversationId}/link-preview/{key}/image', [LinkPreviewController::class, 'draftImage'])
                ->whereNumber('conversationId')->where('key', '[a-f0-9]{64}')->name('link-preview.draft-image');
            Route::get('conversations/{conversationId}/messages/{messageId}/link-preview/image', [LinkPreviewController::class, 'messageImage'])
                ->whereNumber(['conversationId', 'messageId'])->name('link-preview.message-image');
        });

        Route::middleware(array_filter([config('inner-threads.routing.link_preview_throttle')]))
            ->post('conversations/{conversationId}/link-preview', [LinkPreviewController::class, 'lookup'])
            ->whereNumber('conversationId')->name('link-preview.lookup');

        Route::middleware(array_filter([config('inner-threads.routing.send_throttle')]))
            ->post('conversations/{conversationId}/messages', [MessageController::class, 'store'])
            ->whereNumber('conversationId')->name('messages.store');

        Route::middleware(array_filter([config('inner-threads.routing.write_throttle')]))->group(function (): void {
            Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::post('profile/photo', [ProfileController::class, 'storePhoto'])->name('profile.photo.store');
            Route::delete('profile/photo', [ProfileController::class, 'destroyPhoto'])->name('profile.photo.destroy');
            Route::put('conversations/delivery', [MessageController::class, 'acknowledgeDelivery'])->name('conversations.delivery');
            Route::post('conversations/direct', [ConversationController::class, 'direct'])->name('conversations.direct');
            Route::post('conversations/group', [ConversationController::class, 'group'])->name('conversations.group');

            Route::prefix('conversations/{conversationId}')->where(['conversationId' => '[0-9]+'])->group(function (): void {
                Route::patch('/', [ConversationController::class, 'rename'])->name('conversations.rename');
                Route::delete('/', [ConversationController::class, 'archive'])->name('conversations.archive');
                Route::post('photo', [ConversationController::class, 'storePhoto'])->name('conversations.photo.store');
                Route::delete('photo', [ConversationController::class, 'removePhoto'])->name('conversations.photo.destroy');
                Route::post('members', [ConversationController::class, 'addMembers'])->name('members.store');
                Route::patch('members', [ConversationController::class, 'role'])->name('members.role');
                Route::delete('members', [ConversationController::class, 'removeMember'])->name('members.destroy');
                Route::put('preferences', [ConversationController::class, 'preferences'])->name('conversations.preferences');
                Route::put('archive', [ConversationController::class, 'memberArchive'])->name('conversations.member-archive');
                Route::put('receipt', [MessageController::class, 'receipt'])->name('conversations.receipt');
                Route::patch('messages/{messageId}', [MessageController::class, 'edit'])->whereNumber('messageId')->name('messages.edit');
                Route::delete('messages', [MessageController::class, 'deleteMany'])->name('messages.destroy-many');
                Route::delete('messages/{messageId}', [MessageController::class, 'delete'])->whereNumber('messageId')->name('messages.destroy');
                Route::put('messages/{messageId}/star', [MessageController::class, 'star'])->whereNumber('messageId')->name('messages.star');
                Route::put('messages/{messageId}/reaction', [MessageController::class, 'react'])->whereNumber('messageId')->name('messages.reaction');
            });
        });
    });
