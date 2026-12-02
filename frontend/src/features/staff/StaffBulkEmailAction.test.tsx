import { afterEach, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { I18nProvider } from '@/i18n/I18nContext';
import type { ReactElement } from 'react';
import { StaffBulkEmailAction, staffEmailRecipients } from './StaffBulkEmailAction';
const renderAction=(ui:ReactElement)=>render(<I18nProvider>{ui}</I18nProvider>);
afterEach(()=>{vi.restoreAllMocks();localStorage.clear();});

it('normalizes addresses, removes duplicate recipients and rejects injected address lists',()=>{
  expect(staffEmailRecipients([' Doctor+tag@example.edu ','doctor+tag@EXAMPLE.edu',null,'','bad','x@example.edu,other@example.edu','x@example.edu\nBcc:bad@example.edu','head@example.edu'])).toEqual(['Doctor+tag@example.edu','head@example.edu']);
});
it('opens a single Gmail Bcc draft without sending a message',()=>{
  renderAction(<StaffBulkEmailAction audience="supervisors" addresses={['first@example.edu','second@example.edu']}/>);
  const link=screen.getByRole('link',{name:'Email all supervisors'});
  const url=new URL(link.getAttribute('href')!);
  expect(url.origin).toBe('https://mail.google.com');
  expect(url.searchParams.get('bcc')).toBe('first@example.edu,second@example.edu');
  expect(url.searchParams.get('to')).toBeNull();expect(link).toHaveAttribute('target','_blank');
});
it('disables the action when no usable addresses exist',()=>{
  renderAction(<StaffBulkEmailAction audience="heads" addresses={['',null,'invalid']}/>);
  expect(screen.getByRole('button',{name:'Email all department heads'})).toBeDisabled();
});
it('keeps every address available when the Gmail compose URL would be too long',async()=>{
  const emails=Array.from({length:300},(_,i)=>`staff${i}@example.edu`);
  const user=userEvent.setup();const copy=vi.spyOn(navigator.clipboard,'writeText').mockResolvedValue();
  renderAction(<StaffBulkEmailAction audience="heads" addresses={emails}/>);
  await user.click(screen.getByRole('button',{name:'Email all department heads'}));
  const dialog=screen.getByRole('dialog');expect(within(dialog).getByLabelText('Addresses to copy')).toHaveValue(emails.join(','));
  const gmail=within(dialog).getByRole('link',{name:'Copy & open Gmail'});
  expect(new URL(gmail.getAttribute('href')!).searchParams.get('bcc')).toBeNull();
  gmail.addEventListener('click',e=>e.preventDefault());await user.click(gmail);
  expect(copy).toHaveBeenCalledWith(emails.join(','));expect(await within(dialog).findByRole('status')).toHaveTextContent('All addresses copied');
});
