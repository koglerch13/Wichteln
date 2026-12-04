# Vibecode Wichteln[^1]

A simple Secret Santa tool with no persistent storage. Try it here: [wichteln.kogler.dev](https://wichteln.kogler.dev) 

All of the Secret Santa tools I have tried so far are very annoying to use - they require an email address, which you'll have to confirm and then get annoying emails even months after the event. This is a simple alternative:

1. Create a group
2. Get a dedicated link for each participant
3. Send out the links to everyone through whichever channel you choose (WhatsApp, Signal, email, whatever)
4.  The participants simply open their link and see the name they drew 
5. That's it.

It takes only a few seconds to set up a group, and it will never bother anyone with confirmation/reminder or even promo emails.

## Stateless

Everything is encrypted and encoded directly in the links. That mean nothing is ever stored on the server.

When created, the app packs the group into a short binary blob and encrypts and signs it with a hard-coded secret at the top of index.php[^2]. 

The blob is then encoded so it fits into an URL. Every user's link contains a slightly different blob, because it contains who the link belongs to. 

There is also some randomness when the group gets created, so creating the exact same group twice will always result in different links and a different draw. 

The drawing result is not stored in the link - it gets deterministically recalculated every time you access your link.

## AI disclosure

This was completely vibe-coded.



[^1]: Wichteln is the German word for Secret Santa
[^2]: Hard-coding a secret is usually an awful thing, of course. However, I opted for simplicity over security. This is a pretty low-stakes application that relies heavily on trust anyway.