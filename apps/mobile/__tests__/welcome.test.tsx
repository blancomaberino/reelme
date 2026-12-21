import { fireEvent, render, screen } from '@testing-library/react-native';

import WelcomeScreen from '../app/(auth)/welcome';

import { mockRouter } from '../jest.setup';

describe('WelcomeScreen', () => {
  it('renders the app title', () => {
    render(<WelcomeScreen />);

    expect(screen.getByText('Reelmap')).toBeTruthy();
  });

  it('lets you look around without an account', () => {
    render(<WelcomeScreen />);

    fireEvent.press(screen.getByTestId('welcome-explore'));

    expect(mockRouter.replace).toHaveBeenCalledWith('/(main)/map');
  });
});
