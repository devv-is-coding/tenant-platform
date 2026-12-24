/*
 * The staff side of a chat's messages (CP-16). The messages live only in
 * Firestore: this signs the member of staff in with the custom token the app
 * gives them (tenant.chat.token), listens to `{chatPath}/messages` in the
 * order they were sent, and sends a reply as the signed-in staff user. The
 * security rules (firestore.rules) decide who may read and write.
 */
import { initializeApp, getApps } from 'firebase/app';
import { getAuth, signInWithCustomToken } from 'firebase/auth';
import {
    addDoc,
    collection,
    doc,
    getFirestore,
    onSnapshot,
    orderBy,
    query,
    serverTimestamp,
} from 'firebase/firestore';

/**
 * The one Firebase app of the page, made on first use.
 */
function firebaseApp(config) {
    return getApps()[0] ?? initializeApp(config);
}

/**
 * Sign in as the member of staff, unless already signed in as them.
 */
async function signIn(app, tokenUrl) {
    const auth = getAuth(app);

    if (auth.currentUser) {
        return auth.currentUser;
    }

    const response = await fetch(tokenUrl, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw new Error(`The chat token was refused (${response.status}).`);
    }

    const { token } = await response.json();
    const { user } = await signInWithCustomToken(auth, token);

    return user;
}

/**
 * Open one chat's messages: `onMessages` is called with the full list, oldest
 * first, every time it changes, and `onEnded` once if an `open` chat ends, by
 * the header the server writes at `chatPath`. Resolves to `{ uid, send(text), close() }`.
 */
export async function openChat({ config, tokenUrl, chatPath, open }, onMessages, onError, onEnded) {
    const app = firebaseApp(config);
    const user = await signIn(app, tokenUrl);
    const messages = collection(getFirestore(app), chatPath, 'messages');

    const stopMessages = onSnapshot(
        query(messages, orderBy('sent_at')),
        (snapshot) => {
            onMessages(snapshot.docs.map((message) => {
                const data = message.data({ serverTimestamps: 'estimate' });

                return {
                    id: message.id,
                    sender: data.sender,
                    text: data.text,
                    sentAt: data.sent_at?.toDate() ?? null,
                };
            }));
        },
        onError,
    );

    // Losing this one only means the page learns of the end on its next request.
    const stopHeader = open
        ? onSnapshot(doc(getFirestore(app), chatPath), (header) => {
            if (header.data()?.status === 'closed') {
                stopHeader();
                onEnded();
            }
        }, () => {})
        : () => {};

    return {
        uid: user.uid,
        send: (text) => addDoc(messages, { sender: user.uid, text, sent_at: serverTimestamp() }),
        close: () => {
            stopMessages();
            stopHeader();
        },
    };
}
