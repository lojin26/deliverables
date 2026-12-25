<?php
/** Chat controllers: view conversation, send message. Only verified participants. */
declare(strict_types=1);

function chat_guard(int $matchId, array $u): array
{
    $p = match_parties($matchId);
    if (!$p || $p['Status'] !== 'Verified') {
        http_response_code(403);
        render('error', ['code' => 403, 'message' => t('error.chat_unavailable')]);
        exit;
    }
    $uid = (int)$u['User_ID'];
    if (!in_array($uid, [(int)$p['Claimant_ID'], (int)$p['Owner_ID']], true)) {
        http_response_code(403);
        render('error', ['code' => 403, 'message' => t('error.chat_not_participant')]);
        exit;
    }
    return $p;
}

function ctl_chat(): void
{
    $u = require_login();
    $matchId = (int)get('match_id');
    $p = chat_guard($matchId, $u);
    $conv = pdo_row('SELECT * FROM conversations WHERE Match_ID = :m', [':m' => $matchId]);
    if (!$conv) {
        http_response_code(404);
        render('error', ['code' => 404, 'message' => t('error.conversation_missing')]);
        return;
    }
    // mark the other party's messages as read
    db()->prepare('UPDATE messages SET Is_Read=1 WHERE Conversation_ID=:c AND Sender_ID<>:u')
        ->execute([':c' => (int)$conv['Conversation_ID'], ':u' => (int)$u['User_ID']]);
    $messages = pdo_all(
        'SELECT m.*, a.Mime_Type, a.Width, a.Height
           FROM messages m LEFT JOIN attachments a ON a.Attachment_ID = m.Attachment_ID
          WHERE m.Conversation_ID = :c ORDER BY m.Sent_At ASC, m.Message_ID ASC',
        [':c' => (int)$conv['Conversation_ID']]
    );
    $otherId = (int)$u['User_ID'] === (int)$p['Claimant_ID'] ? (int)$p['Owner_ID'] : (int)$p['Claimant_ID'];
    $otherName = (string)pdo_one('SELECT Full_Name FROM users WHERE User_ID=:u', [':u' => $otherId]);
    render('chat', [
        'match'       => ['Match_ID' => $matchId, 'Title' => $p['Title']],
        'messages'    => $messages,
        'other_name'  => $otherName,
        'max_upload'  => UploadService::humanBytes(UploadService::effectiveMaxBytes()),
    ]);
}

function ctl_chat_send(): void
{
    $u = require_login();
    Csrf::check();
    $matchId = (int)get('match_id');
    chat_guard($matchId, $u);
    $text = trim((string)post('message'));
    $conv = pdo_row('SELECT * FROM conversations WHERE Match_ID = :m', [':m' => $matchId]);
    if (!$conv) {
        redirect(url('chat', ['match_id' => $matchId]));
    }

    // The image first. If it is rejected the message is not sent at all, so nobody is
    // told their photograph went through when it did not.
    $attachmentId = null;
    if (isset($_FILES['image'])) {
        $up = app()->attachments->store($_FILES['image'], (int)$u['User_ID']);
        if (!$up['ok']) {
            flash('danger', (string)$up['error']);
            redirect(url('chat', ['match_id' => $matchId]));
        }
        $attachmentId = $up['attachment_id'];
    }
    // A message has to BE something: text, an image, or both.
    if ($text === '' && $attachmentId === null) {
        flash('warning', t('chat.empty_message'));
        redirect(url('chat', ['match_id' => $matchId]));
    }

    db()->prepare(
        'INSERT INTO messages (Conversation_ID, Sender_ID, Message_Text, Attachment_ID)
         VALUES (:c, :s, :t, :a)'
    )->execute([
        ':c' => (int)$conv['Conversation_ID'], ':s' => (int)$u['User_ID'],
        ':t' => mb_substr($text, 0, 2000), ':a' => $attachmentId,
    ]);
    app()->log->write((int)$u['User_ID'], 'MESSAGE_SENT', 'Match', $matchId);

    // Tell the other participant. Which of the two notifications is used says only
    // whether an image arrived — never a word of what was written.
    $parties = match_parties($matchId);
    if ($parties !== null) {
        $otherId = (int)$u['User_ID'] === (int)$parties['Claimant_ID']
            ? (int)$parties['Owner_ID'] : (int)$parties['Claimant_ID'];
        app()->notify->push(
            $otherId, 'chat',
            $attachmentId !== null ? 'notify.new_image' : 'notify.new_message',
            ['name' => (string)$u['Full_Name']],
            'chat', ['match_id' => $matchId]
        );
    }
    redirect(url('chat', ['match_id' => $matchId]));
}
