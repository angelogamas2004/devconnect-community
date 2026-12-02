document.addEventListener('DOMContentLoaded', () => {
    const mobileNav = document.querySelector('.sidebar .nav-menu');
    const activeNavLink = mobileNav && mobileNav.querySelector('.nav-link.active');
    if (
        mobileNav instanceof HTMLElement
        && activeNavLink instanceof HTMLElement
        && window.matchMedia('(max-width: 900px)').matches
    ) {
        const navBounds = mobileNav.getBoundingClientRect();
        const activeBounds = activeNavLink.getBoundingClientRect();
        if (activeBounds.left < navBounds.left) {
            mobileNav.scrollLeft += activeBounds.left - navBounds.left;
        } else if (activeBounds.right > navBounds.right) {
            mobileNav.scrollLeft += activeBounds.right - navBounds.right;
        }
    }

    document.addEventListener('click', async (event) => {
        const target = event.target instanceof Element ? event.target.closest('[data-community-share]') : null;
        if (!(target instanceof HTMLButtonElement)) {
            return;
        }

        const shareUrl = new URL(target.dataset.shareUrl || '', window.location.origin).href;
        if (typeof navigator.share === 'function') {
            try {
                await navigator.share({ title: document.title, url: shareUrl });
            } catch (error) {
                if (!(error instanceof DOMException) || error.name !== 'AbortError') {
                    window.alert('Unable to share this post right now.');
                }
            }
            return;
        }

        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            try {
                await navigator.clipboard.writeText(shareUrl);
                window.alert('Post link copied.');
            } catch (error) {
                window.prompt('Copy this post link:', shareUrl);
            }
            return;
        }

        window.prompt('Copy this post link:', shareUrl);
    });

    const communityComposer = document.querySelector('[data-community-composer]');
    if (communityComposer instanceof HTMLElement) {
        const anonymousToggle = communityComposer.querySelector('[data-community-anonymous-toggle]');
        const displayName = communityComposer.querySelector('[data-community-display-name]');
        const avatar = communityComposer.querySelector('[data-community-avatar]');
        if (
            anonymousToggle instanceof HTMLInputElement
            && displayName instanceof HTMLElement
            && avatar instanceof HTMLElement
        ) {
            anonymousToggle.addEventListener('change', () => {
                const anonymous = anonymousToggle.checked;
                displayName.textContent = anonymous
                    ? (displayName.dataset.anonymousName || '')
                    : (displayName.dataset.profileName || '');
                avatar.classList.toggle('anonymous-avatar', anonymous);
                const avatarUrl = anonymous
                    ? (avatar.dataset.anonymousAvatarUrl || '')
                    : (avatar.dataset.profileAvatarUrl || '');
                avatar.replaceChildren();
                if (avatarUrl) {
                    const image = document.createElement('img');
                    image.className = 'community-avatar-photo';
                    image.src = avatarUrl;
                    image.alt = '';
                    avatar.appendChild(image);
                } else {
                    avatar.innerHTML = anonymous
                        ? '<i class="bi bi-incognito"></i>'
                        : '<i class="bi bi-person-circle"></i>';
                }
            });
        }
    }

    document.querySelectorAll('.community-reaction-picker').forEach((picker) => {
        const summary = picker.querySelector(':scope > summary');
        if (!(summary instanceof HTMLElement)) {
            return;
        }

        let pressTimer = 0;
        let longPressTriggered = false;
        let startX = 0;
        let startY = 0;
        const cancelPress = () => {
            if (pressTimer) {
                window.clearTimeout(pressTimer);
                pressTimer = 0;
            }
        };

        summary.addEventListener('pointerdown', (event) => {
            if (event.pointerType === 'mouse' || event.button !== 0) {
                return;
            }

            startX = event.clientX;
            startY = event.clientY;
            longPressTriggered = false;
            pressTimer = window.setTimeout(() => {
                picker.open = true;
                longPressTriggered = true;
                pressTimer = 0;
            }, 450);
        });
        summary.addEventListener('pointermove', (event) => {
            if (Math.abs(event.clientX - startX) > 12 || Math.abs(event.clientY - startY) > 12) {
                cancelPress();
            }
        });
        summary.addEventListener('pointerup', cancelPress);
        summary.addEventListener('pointercancel', () => {
            cancelPress();
            longPressTriggered = false;
        });
        summary.addEventListener('pointerleave', cancelPress);
        summary.addEventListener('click', (event) => {
            if (longPressTriggered) {
                event.preventDefault();
                longPressTriggered = false;
            }
        });
        summary.addEventListener('contextmenu', (event) => {
            if (longPressTriggered) {
                event.preventDefault();
            }
        });
    });

    document.querySelectorAll('[data-profile-bio]').forEach((field) => {
        if (!(field instanceof HTMLTextAreaElement)) {
            return;
        }
        const counter = field.parentElement.querySelector('[data-profile-bio-counter]');
        if (!(counter instanceof HTMLElement)) {
            return;
        }

        const updateCounter = () => {
            counter.textContent = `${Array.from(field.value).length} / ${field.maxLength}`;
        };
        field.addEventListener('input', updateCounter);
        updateCounter();
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        if (form.hasAttribute('data-logout-confirm')) {
            if (form.dataset.confirmed === 'true') {
                delete form.dataset.confirmed;
                return;
            }

            const dialog = document.getElementById('logout-confirm-dialog');
            if (!(dialog instanceof HTMLDialogElement)) {
                return;
            }

            event.preventDefault();
            dialog.showModal();
            return;
        }

        const isDelete = form.hasAttribute('data-confirm-delete');
        const message = form.dataset.confirm || (isDelete ? 'Are you sure you want to delete this item? This action cannot be undone.' : '');
        if (!message) {
            return;
        }

        if (form.dataset.confirmed === 'true') {
            delete form.dataset.confirmed;
            return;
        }

        event.preventDefault();
        if (window.confirm(message)) {
            form.dataset.confirmed = 'true';
            form.requestSubmit(event.submitter);
        }
    });

    const logoutDialog = document.getElementById('logout-confirm-dialog');
    const logoutForm = document.querySelector('form[data-logout-confirm]');
    const confirmLogoutButton = document.getElementById('confirm-logout');
    const cancelLogoutButton = document.getElementById('cancel-logout');
    if (
        logoutDialog instanceof HTMLDialogElement
        && logoutForm instanceof HTMLFormElement
        && confirmLogoutButton instanceof HTMLButtonElement
        && cancelLogoutButton instanceof HTMLButtonElement
    ) {
        cancelLogoutButton.addEventListener('click', () => logoutDialog.close());
        confirmLogoutButton.addEventListener('click', () => {
            logoutDialog.close();
            logoutForm.dataset.confirmed = 'true';
            logoutForm.requestSubmit();
        });
    }

    document.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[data-confirm]') : null;
        if (!(link instanceof HTMLAnchorElement) || window.confirm(link.dataset.confirm || 'Are you sure?')) {
            return;
        }

        event.preventDefault();
    });

    const themeToggle = document.querySelector('.theme-toggle');
    if (themeToggle) {
        const savedTheme = localStorage.getItem('devconnect-theme') || 'dark';
        document.body.dataset.theme = savedTheme;
        themeToggle.innerHTML = savedTheme === 'dark' ? '<i class="bi bi-sun"></i>' : '<i class="bi bi-moon-stars"></i>';

        themeToggle.addEventListener('click', () => {
            const nextTheme = document.body.dataset.theme === 'dark' ? 'light' : 'dark';
            document.body.dataset.theme = nextTheme;
            localStorage.setItem('devconnect-theme', nextTheme);
            themeToggle.innerHTML = nextTheme === 'dark' ? '<i class="bi bi-sun"></i>' : '<i class="bi bi-moon-stars"></i>';
        });
    }

    const messengerShell = document.querySelector('.messenger-shell');
    const conversationBackButton = document.querySelector('[data-messenger-back]');
    if (messengerShell instanceof HTMLElement && conversationBackButton instanceof HTMLButtonElement) {
        if (Number(messengerShell.dataset.conversationId || 0) > 0) {
            messengerShell.classList.add(
                messengerShell.dataset.conversationExplicit === 'true'
                    ? 'mobile-chat-view'
                    : 'mobile-conversation-list'
            );
        }

        conversationBackButton.addEventListener('click', () => {
            messengerShell.classList.remove('mobile-chat-view');
            messengerShell.classList.add('mobile-conversation-list');
            const activeConversation = messengerShell.querySelector('.conversation-item.active');
            const conversationSearch = document.getElementById('conversation-search');
            if (activeConversation instanceof HTMLElement) {
                activeConversation.focus();
            } else if (conversationSearch instanceof HTMLInputElement) {
                conversationSearch.focus();
            }
        });
    }

    const search = document.getElementById('conversation-search');
    if (search) {
        search.addEventListener('input', () => {
            const term = search.value.trim().toLocaleLowerCase();
            document.querySelectorAll('.conversation-item').forEach((item) => {
                item.hidden = !item.textContent.toLocaleLowerCase().includes(term);
            });
        });
    }

    const friendsDirectory = document.querySelector('[data-friends-directory]');
    const friendSearch = document.querySelector('[data-friend-search]');
    const friendCards = Array.from(document.querySelectorAll('[data-friend-card]'));
    const friendFilters = Array.from(document.querySelectorAll('[data-friend-filter]'));
    const friendNoResults = document.querySelector('[data-friends-no-results]');
    if (friendsDirectory instanceof HTMLElement && friendCards.length > 0) {
        let activeFriendFilter = 'all';
        const updateFriendDirectory = () => {
            const term = friendSearch instanceof HTMLInputElement
                ? friendSearch.value.trim().toLocaleLowerCase()
                : '';
            let visibleCount = 0;
            friendCards.forEach((card) => {
                const state = card.dataset.friendState || '';
                const matchesFilter = activeFriendFilter === 'all'
                    || (activeFriendFilter === 'requests' && state === 'incoming')
                    || (activeFriendFilter === 'friends' && state === 'friend');
                const profileText = card.querySelector('.friend-card-profile')?.textContent?.toLocaleLowerCase() || '';
                const visible = matchesFilter && profileText.includes(term);
                card.hidden = !visible;
                if (visible) {
                    visibleCount++;
                }
            });
            if (friendNoResults instanceof HTMLElement) {
                friendNoResults.hidden = visibleCount > 0;
            }
        };

        friendFilters.forEach((filter) => {
            filter.addEventListener('click', () => {
                activeFriendFilter = filter.dataset.friendFilter || 'all';
                friendFilters.forEach((button) => {
                    const active = button === filter;
                    button.classList.toggle('active', active);
                    button.classList.toggle('btn-primary', active);
                    button.classList.toggle('btn-outline-secondary', !active);
                });
                updateFriendDirectory();
            });
        });
        if (friendSearch instanceof HTMLInputElement) {
            friendSearch.addEventListener('input', updateFriendDirectory);
        }
        updateFriendDirectory();
    }

    document.querySelectorAll('.password-toggle').forEach((toggle) => {
        toggle.addEventListener('click', () => {
            const field = toggle.closest('.password-field')?.querySelector('input');
            if (!(field instanceof HTMLInputElement)) {
                return;
            }

            const shouldReveal = field.type === 'password';
            field.type = shouldReveal ? 'text' : 'password';
            toggle.setAttribute('aria-pressed', String(shouldReveal));
            toggle.setAttribute('aria-label', shouldReveal ? 'Hide password' : 'Show password');
            toggle.innerHTML = shouldReveal ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
        });
    });

    document.querySelectorAll('[data-rules-wizard]').forEach((wizard) => {
        const steps = Array.from(wizard.querySelectorAll('[data-rule-step]'));
        const nextButton = wizard.querySelector('[data-rule-next]');
        const doneButton = wizard.querySelector('[data-rule-done]');
        const progress = wizard.querySelector('[data-rule-progress]');
        if (steps.length === 0 || !(nextButton instanceof HTMLButtonElement) || !(doneButton instanceof HTMLButtonElement)) {
            return;
        }

        let currentStep = 0;
        const showStep = (step) => {
            steps.forEach((item, index) => {
                item.hidden = index !== step;
            });
            currentStep = step;
            if (progress) {
                progress.textContent = `Rule ${step + 1} of ${steps.length}`;
            }
            const isLastStep = step === steps.length - 1;
            nextButton.hidden = isLastStep;
            doneButton.hidden = !isLastStep;
        };

        nextButton.addEventListener('click', () => {
            if (currentStep < steps.length - 1) {
                showStep(currentStep + 1);
            }
        });
        showStep(0);
    });

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const reactionTrigger = target?.closest('.talent-reaction-button');
        if (reactionTrigger instanceof HTMLButtonElement && reactionTrigger.type === 'button') {
            const picker = reactionTrigger.closest('.talent-reaction-picker');
            const menu = picker?.querySelector('.talent-reaction-menu');
            if (menu instanceof HTMLElement) {
                const isOpen = !menu.hidden;
                menu.hidden = isOpen;
                reactionTrigger.setAttribute('aria-expanded', String(!isOpen));
            }
            return;
        }

        const replyTrigger = target?.closest('.talent-reply-toggle');
        if (replyTrigger instanceof HTMLButtonElement) {
            const formId = replyTrigger.getAttribute('aria-controls');
            const replyForm = formId ? document.getElementById(formId) : null;
            const textarea = replyForm?.querySelector('textarea');
            if (replyForm instanceof HTMLFormElement && textarea instanceof HTMLTextAreaElement) {
                replyForm.hidden = !replyForm.hidden;
                replyTrigger.setAttribute('aria-expanded', String(!replyForm.hidden));
                if (!replyForm.hidden) {
                    replyForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    textarea.focus({ preventScroll: true });
                }
            }
            return;
        }

        const commentLink = target?.closest('.talent-comment-link');
        if (commentLink instanceof HTMLAnchorElement) {
            const comments = document.querySelector(commentLink.getAttribute('href') || '');
            const textarea = comments?.querySelector('.talent-comment-form:not(.talent-reply-form) textarea');
            if (comments instanceof HTMLElement && textarea instanceof HTMLTextAreaElement) {
                event.preventDefault();
                comments.scrollIntoView({ behavior: 'smooth', block: 'center' });
                textarea.focus({ preventScroll: true });
            }
            return;
        }

        document.querySelectorAll('.talent-reaction-menu:not([hidden])').forEach((menu) => {
            if (menu instanceof HTMLElement && !menu.closest('.talent-reaction-picker')?.contains(target)) {
                menu.hidden = true;
                menu.closest('.talent-reaction-picker')?.querySelector('.talent-reaction-button')?.setAttribute('aria-expanded', 'false');
            }
        });
    });

    const messenger = document.querySelector('.messenger-shell');
    const appBase = document.body.dataset.appBase || '';
    const currentUserId = Number(document.body.dataset.userId || 0);
    if (currentUserId < 1) {
        return;
    }

    const messagesLink = document.querySelector('.nav-link[href*="page=messages"]');
    const helpCenterLink = document.querySelector('.nav-link[href*="page=help-center"]');
    const unreadCountForLink = (link) => {
        const label = link?.querySelector('.message-unread-badge')?.getAttribute('aria-label') || '';
        const match = label.match(/(\d+)\s+unread/i);
        return match ? Number(match[1]) : 0;
    };
    let lastUnreadCount = unreadCountForLink(messagesLink) + unreadCountForLink(helpCenterLink);
    let messageNoticeTimeout = 0;
    const updateUnreadBadge = (link, count, labelSuffix) => {
        if (!link || !Number.isFinite(count)) {
            return;
        }

        let badge = link.querySelector('.message-unread-badge');
        if (count < 1) {
            badge?.remove();
            return;
        }

        if (!badge) {
            badge = document.createElement('span');
            badge.className = 'message-unread-badge';
            link.append(badge);
        }
        badge.textContent = count > 9 ? '9+' : String(count);
        badge.setAttribute('aria-label', `${count} unread ${labelSuffix}`);
    };
    const showNewMessageNotice = (conversationId, targetPage) => {
        document.querySelector('.message-live-notice')?.remove();
        const notice = document.createElement('a');
        notice.className = 'message-live-notice';
        const page = targetPage === 'help-center' ? 'help-center' : 'messages';
        notice.href = `${appBase}/index.php?page=${page}${conversationId > 0 ? `&conversation_id=${encodeURIComponent(conversationId)}` : ''}`;
        notice.setAttribute('role', 'status');
        notice.setAttribute('aria-live', 'polite');
        notice.textContent = page === 'help-center'
            ? 'You have a new support message. Open Help Center'
            : 'You have a new message. Open Messages';
        document.body.append(notice);
        window.clearTimeout(messageNoticeTimeout);
        messageNoticeTimeout = window.setTimeout(() => notice.remove(), 8000);
    };
    const applyUnreadCounts = (messagesCount, supportCount, conversationId = 0, targetPage = 'messages') => {
        if (!Number.isFinite(messagesCount) || !Number.isFinite(supportCount)) {
            return;
        }
        const totalCount = messagesCount + supportCount;
        if (totalCount > lastUnreadCount) {
            showNewMessageNotice(conversationId, targetPage);
        }
        lastUnreadCount = totalCount;
        updateUnreadBadge(messagesLink, messagesCount, 'messages');
        updateUnreadBadge(helpCenterLink, supportCount, 'help center messages');
    };
    const thread = document.getElementById('message-thread');
    const conversationId = messenger?.dataset.conversationId || '0';

    if (!messenger) {
        let unreadPollInProgress = false;
        const pollUnreadMessages = () => {
            if (document.visibilityState !== 'visible' || unreadPollInProgress) {
                return;
            }
            unreadPollInProgress = true;
            fetch(`${appBase}/index.php?page=messages&ajax=1&conversation_id=0`, {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error('Unable to check for new messages.');
                    }
                    return response.json();
                })
                .then((payload) => {
                    const messagesCount = Number(payload.messages_unread_count ?? payload.unread_count);
                    const supportCount = Number(payload.help_center_unread_count ?? 0);
                    if (Number.isInteger(messagesCount) && Number.isInteger(supportCount)) {
                        applyUnreadCounts(
                            messagesCount,
                            supportCount,
                            Number(payload.latest_unread_conversation_id) || 0,
                            payload.latest_unread_page || 'messages'
                        );
                    }
                })
                .catch((error) => console.error(error))
                .finally(() => {
                    unreadPollInProgress = false;
                });
        };
        pollUnreadMessages();
        window.setInterval(pollUnreadMessages, 5000);
        return;
    }

    let renderedMessageState = thread
        ? Array.from(thread.querySelectorAll('.message-row')).map((row) => row.dataset.messageId || '').join(',')
        : '';
    const renderMessages = (messages) => {
        if (!thread) {
            return;
        }

        const nextMessageState = messages.map((message) => String(message.id || '')).join(',');
        if (nextMessageState === renderedMessageState) {
            return;
        }
        renderedMessageState = nextMessageState;

        const wasNearBottom = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 80;
        thread.replaceChildren();
        if (messages.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'chat-empty';
            const icon = document.createElement('span');
            icon.className = 'empty-icon';
            icon.innerHTML = '<i class="bi bi-chat-square-text"></i>';
            const title = document.createElement('strong');
            title.textContent = 'No messages yet';
            const description = document.createElement('p');
            description.textContent = 'Send a message to start your support conversation.';
            empty.append(icon, title, description);
            thread.append(empty);
            return;
        }

        const userRole = document.body.dataset.userRole || '';
        messages.forEach((message) => {
            const isMine = Number(message.sender_id) === currentUserId;
            const row = document.createElement('div');
            row.className = 'message-row' + (isMine ? ' mine' : '');
            const bubble = document.createElement('div');
            bubble.className = 'bubble';
            const actions = document.createElement('div');
            actions.className = 'bubble-actions';
            const reply = document.createElement('button');
            reply.className = 'message-reply';
            reply.type = 'button';
            reply.setAttribute('aria-label', `Reply to message from ${message.first_name || 'User'}`);
            reply.title = 'Reply';
            reply.innerHTML = '<i class="bi bi-reply-fill"></i>';
            actions.append(reply);
            if (userRole === 'admin' || isMine) {
                const deleteForm = document.createElement('form');
                deleteForm.method = 'post';
                deleteForm.className = 'message-delete-form';
                deleteForm.dataset.confirm = 'Delete this message? This cannot be undone.';
                const fields = {
                    action: 'delete_message',
                    csrf_token: messenger.dataset.csrf || '',
                    message_id: String(message.id || ''),
                    conversation_id: String(message.conversation_id || conversationId || ''),
                    return_page: messenger.dataset.page || 'messages',
                };
                Object.keys(fields).forEach((name) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = fields[name];
                    deleteForm.append(input);
                });
                const deleteButton = document.createElement('button');
                deleteButton.className = 'message-delete';
                deleteButton.type = 'submit';
                deleteButton.title = 'Delete';
                deleteButton.setAttribute('aria-label', 'Delete message');
                deleteButton.innerHTML = '<i class="bi bi-trash"></i>';
                deleteForm.append(deleteButton);
                actions.append(deleteForm);
            }
            const meta = document.createElement('div');
            meta.className = 'bubble-meta';
            const senderPhoto = document.createElement(message.profile_photo_path && message.profile_photo_mime ? 'img' : 'span');
            senderPhoto.className = 'message-sender-avatar';
            if (senderPhoto instanceof HTMLImageElement) {
                senderPhoto.src = `${appBase}/index.php?page=profile-photo&user_id=${encodeURIComponent(message.sender_user_id || message.sender_id || '')}`;
                senderPhoto.alt = '';
            } else {
                senderPhoto.classList.add('message-sender-avatar-fallback');
                senderPhoto.textContent = (message.first_name || 'U').charAt(0).toUpperCase();
            }
            const senderMeta = document.createElement('span');
            senderMeta.textContent = `${message.first_name || 'User'} ${message.last_name || ''} · ${message.created_at || ''}`;
            meta.append(senderPhoto, senderMeta);
            const body = document.createElement('div');
            body.className = 'bubble-body';
            body.textContent = message.body || '';
            bubble.append(actions, meta, body);

            if (message.attachment_path && Number.isInteger(Number(message.id)) && Number(message.id) > 0) {
                const attachment = document.createElement('a');
                attachment.className = 'attachment-link';
                attachment.href = `${appBase}/index.php?page=attachment&id=${encodeURIComponent(message.id)}`;
                attachment.textContent = `Download ${message.attachment_name || 'attachment'}`;
                bubble.append(attachment);
            }

            row.append(bubble);
            thread.append(row);
        });

        if (wasNearBottom) {
            thread.scrollTop = thread.scrollHeight;
        }
    };

    if (thread && thread.querySelector('.message-row')) {
        thread.scrollTop = thread.scrollHeight;
    }

    if (thread) {
        thread.addEventListener('click', (event) => {
            const target = event.target instanceof Element ? event.target.closest('.message-reply') : null;
            if (!(target instanceof HTMLButtonElement)) {
                return;
            }

            const row = target.closest('.message-row');
            const messageBody = row?.querySelector('.bubble-body')?.textContent?.trim();
            const composerField = document.querySelector('.chat-composer textarea');
            if (!messageBody || !(composerField instanceof HTMLTextAreaElement)) {
                return;
            }

            const quotedMessage = messageBody.split('\n').map((line) => `> ${line}`).join('\n');
            composerField.value = `${quotedMessage}\n\n${composerField.value}`.trimStart();
            composerField.focus();
            composerField.setSelectionRange(composerField.value.length, composerField.value.length);
        });
    }

    let conversationPollInProgress = false;
    const pollConversation = () => {
        if (document.visibilityState !== 'visible' || conversationPollInProgress) {
            return;
        }

        conversationPollInProgress = true;
        fetch(`${appBase}/index.php?page=${encodeURIComponent(messenger.dataset.page || 'messages')}&ajax=1&conversation_id=${encodeURIComponent(conversationId)}`, {
            cache: 'no-store',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Unable to check for new messages.');
                }
                return response.json();
            })
            .then((payload) => {
                const messagesCount = Number(payload.messages_unread_count ?? payload.unread_count);
                const supportCount = Number(payload.help_center_unread_count ?? 0);
                if (Number.isInteger(messagesCount) && Number.isInteger(supportCount)) {
                    applyUnreadCounts(
                        messagesCount,
                        supportCount,
                        Number(payload.latest_unread_conversation_id) || 0,
                        payload.latest_unread_page || 'messages'
                    );
                }
                if (Array.isArray(payload.messages)) {
                    renderMessages(payload.messages);
                }
            })
            .catch((error) => console.error(error))
            .finally(() => {
                conversationPollInProgress = false;
            });
    };
    pollConversation();
    window.setInterval(pollConversation, 5000);

    const composer = document.querySelector('.chat-composer textarea');
    if (composer) {
        composer.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                composer.form.requestSubmit();
            }
        });
    }
});
